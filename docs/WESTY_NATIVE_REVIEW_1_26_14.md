# Westy 1.26.14 native candidate review

## October 10 tooling status

The fixed 1.26.14 backend workflow and its verifier were retired during the
1.26.19 check/tooling cleanup. Their current-main source checks required the
old Milepost `d749cd03` / Safeharbor `c0bab890` policy pair; the private policy
now binds `6ff48db4` / `4b1ff4fd`, so neither direction was usable on current
main. The release receipts and historical procedure below remain evidence
of the completed 1.26.14 operation, not a currently available deployment route.
The separately hash-bound launch-freshness (`4f0cab0f` -> `f7522b44`) and
manual-admin (`f7522b44` -> `d749cd03`) inverse controllers remain unchanged.
The October 10 CI tooling audit that set its scope has since been removed with the old CI.

Current release status on October 9, 2026: Claude's reviewed companion and
backend corrections passed focused checks and normal GitHub integration. The
compatible Milepost, Safeharbor and ID catalog runtimes are deployed. Private
Full 1.26.14 is signed, independently verified and delivered to Downloads on
8WV-FRANKIE. PR #670 closes its temporary signing authorization; the repository
remains private. Frankie reports installing it and failing live browser and
Notepad acceptance: browser inspection was unavailable, and Notepad failed at
window inventory before launch. The release is not accepted and no all-clear
is claimed. The sections below preserve earlier source-review checkpoints;
the final release and delivery evidence appears at the end.

Read-only incident evidence places one native HTTP 503 immediately before the
Notepad task stopped with `connection_lost`; no observation request was recorded
for that task. The browser attempt completed after `desktop_open` without a
window-inventory call. These are distinct failure paths. An isolated Windows
fixture also reproduced a UI Automation read retaining the shared read slot
after timeout; that defect is not proven to have caused either owner attempt.
The existing Astra Max repair worker is correcting measured native failures
and adding bounded content-free tool-availability diagnostics. Source checks
and signing of 1.26.14 do not establish working control on the laptop.

Claude task T-20261009-03-westy-next-release-control W3 authored three commits
over `220dfcde11b186c85529f6706c1082c7683c5084`, ending at
`6e6e74649841b883fabb11f9b009d31608562768`. The superintendent integrated those
commits unchanged over main `e20d6366a61964a1ccde910ae0b22faa79619a78` in its
isolated `codex/westy-12614-native-integration` branch. Tested source head:
`cc7aa50c5b749b09c754f660d75782826e3ad2e3`. All eight changed source/test files
match the reviewed Claude head byte for byte. Subsequent documentation changes
do not change those tested files.

The repairs cover bounded desktop-read contention, truthful preflight and
post-capture results, atomic Unicode character delivery and partial-input key
release, startup readiness and local text readback, and reachable Companion
window placement. Existing Stop, target identity and uncertain-result semantics
remain in place. No schema, wire contract, installer version or private signing
policy changed in this source slice.

## Checks actually run by the superintendent

The five checks ran on October 9 on Windows in the isolated integration
checkout, using .NET SDK 10.0.303. No laptop installer or customer session was
used.

| Existing check | Result |
| --- | --- |
| Release build of `agent/WestyDesktop/WestyDesktop.csproj` | PASS, zero warnings/errors |
| `dotnet run` for `agent/WestyDesktop.Tests/WestyDesktop.Tests.csproj` | PASS, 306 assertions |
| Release build of `agent/WestyDesktop.Windows.Tests/WestyDesktop.Windows.Tests.csproj` | PASS, zero warnings/errors |
| Windows fixture executable with an isolated output directory | PASS, 50 launch/window assertions |
| Windows fixture `--takeover` against the built Companion | PASS, 28 production callback/input assertions; recording sender, no injected OS input |

Logs and synthetic images are retained in the superintendent's
`native-12614-checks` evidence directory. The callback fixture exercises the
production assembly's paths through reflection and a recording sender. These
checks establish source and fixture behavior, not an actual Chrome navigation
or Store Notepad edit.

## Dependencies and remaining limits

Safeharbor PR #199, merged as `397b78c5c233cd308b64cab461815cf9f1da0976`,
preserves delivered-versus-verified action reasons. Its compatible runtime cut
must precede the new native producer; GitHub merge alone is not deployment.

The original incident trigger is unproven: slow Chrome UI Automation, delayed
Store Notepad translation, and monitor/DPI changes are hypotheses. An unavailable
window inventory still needs a separately acknowledged backend/native response
lane. Long typing may starve the current UI-thread lease timer; that is a
diagnosis item, not a demonstrated incident cause or an implemented timer fix.
Startup/reconnect and inventory-response work continue under acknowledged
lifecycle and backend claims, as recorded in the follow-up below.

Text readback uses before/after occurrence counts in existing local captures.
It does not export editor content. Autocorrection or delayed application of
input can produce a mismatch; content beyond 65,536 characters is unavailable.
Key chords retain their existing behavior. Window fixtures are DPI-unaware;
real monitor changes and ordinary-input/Stop/task-end acceptance are Frankie's
post-release checks.

The accepted recovery backup, frozen 1.26.13 release, held security work and
unknown job 4446 remain unchanged. No new backup or broad test was performed.

## Earlier W6 lifecycle review and W7 assignment

Claude W6 completed at `fd616e6e518e47a69e75e63d6cfda8058f333324` over the
accepted W3 head. Its two commits change only `CompanionContext.cs` and
`CompanionLaunch.cs`. They are integrated unchanged over merged main
`b0a80417186c6d99d9bbb234d793181f95a0d663` in the superintendent's isolated
`codex/westy-12614-lifecycle-integration` branch. This integration has not yet
passed the final native checks.

Task-scoped poll refusals now preserve the signed-in chat. A stale inventory or
observation response can recover within the task; a replaced task or locked
desktop ends only the matching control grant. A late response cannot stop a
newer grant. Undelivered results remain undelivered and are not replayed.
Actual authentication, expiry and integrity failures retain their existing
connection handling.

WebView2 GPU, utility and other explicitly recoverable process events preserve
the connection. A main renderer exit or hang reopens only the fixed workspace
through the existing connection-check path. Browser-process exit, unknown and
future failure kinds still expose the existing reconnect flow. Reopening the
workspace does not replay inference, input, a form or a command.

The same task's serial Max correction, W7, started at 11:55:27 Pacific. It is
implementing the already mapped startup connection, ordinary connection
presence while Windows is locked with interactive control stopped, and a
truthful unavailable window-inventory response. The chosen response consumes
the bound request without storing a successful inventory; Safeharbor's existing
unavailable-read path is compatible. Genuine successful zero-window inventory
remains valid. These corrections and their affected regressions are pending
the final source handoff; they are not represented as completed here.

Read-only review of the selected Safeharbor source confirms its existing
nonwaiting turn completion and failed accounting paths call exact-bound Stop.
It clears a binding only after a matching stopped result and retains an
unconfirmed identity for recovery. Waiting continuations intentionally retain
their control task. No speculative replacement of that cleanup is included.
The earlier owner report of persistent control still requires actual device
acceptance or a matching trace; source review does not prove its incident cause.

The five affected Windows checks will run on the final serial source, rather
than repeating unchanged W3 checks before the remaining correction. Frank
retains actual startup, locked-session, renderer, browser and Notepad testing.
The version/private packet remains conditional on that corrected source and
the reviewed compatible backend cut. No new installer or signing is claimed.

## W7 completed source and focused checks

W7 finished at 12:27:04 Pacific, source
`4feb56ebce3ffb86541645cef32522f3fa12bc71`, with eight changed files over W6.
The five commits are mechanically integrated unchanged in the same isolated
lifecycle integration branch at
`461bcfca34b4c32a661869bcb64c1f5de5528409`. Complete native, test and three
backend file bytes match the reviewed worker head. No push, merge or deployment
is implied by that integration.

All five affected Windows checks passed on October 9: Companion and Windows
fixture Release builds each had zero warnings/errors; the portable suite passed
323 assertions, the window fixture passed 50, and the production reflection,
recording-sender, SDK-kind and serializer fixture passed 42. Logs are retained
in `Documents/Codex/2026-10-09/westy-12614-main/w7-native-checks`. No injected
OS input, customer session, laptop installer, extra backup or broad retest was
used. The three affected PHP files and database fixture still require normal CI.

The reviewed changes connect once at ordinary and enabled hidden startup,
create real hidden parent handles before WebView initialization, preserve
ordinary authenticated presence during lock while stopping all interactive work,
and consume an unavailable window-inventory answer without a fake empty success
or a replay. Installed hidden-window rendering, sign-in, long lock and actual
browser/Notepad behavior remain the owner's acceptance checks.

W7 also identified a confirmed source interaction: a failed or expired windows
request leaves `request_kind=windows`, and the next targeted observation is
therefore polled as a window inventory. The narrow request-creation correction
is now complete in the W9 source described below. No unrelated execution guard, endpoint busy rule or historical
job is changed to address it. The optional additional hidden-handle fixture is
not added; the owner retains that live check.

## W9 observation routing correction

W9 finished at 13:02:27 Pacific on October 9, source
`0c5c438e5a5a3f04dfa980bf54d78a01aa0919f9`. Main reviewed both complete
diffs and integrated them unchanged. Four added service lines clear only the
stale windows-request marker when creating a new targeted observation. Live
observation metadata and review evidence, windows requests, same-key retries,
expiry handling and every other action remain unchanged. The existing database
fixture adds ten checks for live-evidence preservation and observation routing
after unavailable or expired window-list requests.

PHP lint passed for desktop_service.php, desktop_control_v2.php,
desktop_native.php and desktop_control_v2_mysql_test.php at that exact source.
The focused CI-form fixture subsequently passed on the selected narrow source
`57ef325b505bed64f7a4bd6ae2a6b08bed5fc7f8`: 344 desktop-control assertions,
including the chained authority, shell and terminal checks. It used verified
Coastline PHP 8.3.6, MySQL 8.0.46 and a genuine no-swap tmpfs with synthetic data;
the two isolated containers were stopped and removed. Normal GitHub CI remains
a separate integration gate. Native
source is unchanged from the five passing W7 checks and those checks are not
repeated. The pre-existing short NULL-metadata interval can return invalid_request
instead of observation_stale; both dispatch no action. This patch preserves that
existing behavior and the current idempotency contract. No new guard, historical
job change, production deployment or device acceptance is implied.

The version-only source is frozen at
`8e00fe3ea29b36de3e1d0b01f1ab9c532390f4b6`: Agent 1.26.14, Companion 0.1.10
and MSI 1.26.14.0. Exactly twelve version/fallback/assertion files changed;
the seven existing Node fixtures passed 83 tests. The superintendent reviewed
the full literal-only diff and integrated it unchanged. This functional source
excludes the separate employee activation; its preserved device-role constant
is the deployed pre-feature baseline. A new private controller, matching
backend deployment and signing remain pending. The existing backup is accepted
and Frank retains installation and live acceptance.

## Final current-version fixtures and private backend controller

The final functional candidate is
`d749cd03674e7a13982296f28c5155f323fd67e4`. Two additional existing current-version
assertions in the SNMP and Windows hotfix fixtures now match 1.26.14; their
31 focused tests passed. All other assertions and the earlier 83 passing version
tests remain unchanged. The native diff from Claude W7's final source is only
the companion project version, 0.1.9 to 0.1.10. Claude's implementation and W9's
reviewed observation correction are retained.

The separate 1.26.14 backend workflow uses current reviewed main and its latest
successful push CI as its controller. Its artifact is restricted to the reviewed
`f068406c6e6f07df85d89f073384eee8e31776ea` to `d749cd03` source pair, with
four changed files, no deletions and 449 baseline files in each direction.
It preserves the existing protected receiver, confirmation, source, manifest,
metadata, payload and recovery checks. The historical 1.26.13 route is unchanged.

The new private signing controller binds the complete measured Milepost and
Safeharbor source inventories and native/full archives. Its four activation
fields remain closed until genuine matching runtime and backend readiness are
reviewed. Source preparation does not establish deployment, provider readiness,
signing or laptop acceptance. Existing unknown execution history and job 4446
are preserved. The accepted backup and Frank's installation and testing remain
the release agreement.

The final-head database and mobile CI attempts stopped during container initialization because Docker Hub rate-limited the hosted runners; their application tests did not run. The same packet worker made only two MySQL image registry-prefix changes and the matching existing workflow assertion under the acknowledged three-hunk grant. MySQL 8.0.46 and the full original image digest, test steps, health checks, permissions and deadlines remain unchanged. All 32 existing workflow checks passed. Main independently verified every other byte was preserved and integrated the frozen worker commit 8f025d0516983ff874407bd72787411d7e8582e7 unchanged.

The Google-hosted cache resolved the exact pinned image in an actual read-only Coastline observation. Cache persistence and direct-reference availability are not guaranteed; actual normal GitHub CI must prove the route before merge. This CI-only recovery does not change the reviewed Claude Companion implementation, functional source d749cd03674e7a13982296f28c5155f323fd67e4, Safeharbor source c0bab8901e7fbfcb25275dfa7696a9b7c66c93e0, measured release artifacts or closed signing authorization. Google cache guidance: https://docs.cloud.google.com/artifact-registry/docs/pull-cached-dockerhub-images.
## Merged CI and first backend deployment

PR #668 merged to `b239fab304456c418489872f4f98ebb506b77730` on October 9.
Its final reviewed head and the merged main passed the normal database, mobile
and Windows launch gates. Merged-main CI run `37994131083` completed all thirteen
jobs successfully; mobile `37994131088` and launch `37994131122` also passed.
The image registry-prefix correction therefore has actual CI evidence, while
its future cache availability remains outside this release's guarantees.

The protected Milepost audit `37995429201` and single deployment `37995606377`
succeeded. The running source is the reviewed `d749cd03` candidate, with exactly
four changed files, no deletions and all 449 baseline files verified. Configuration
and receiver inputs were preserved, and the existing exclusive release custody
was physically released after the successful postflight.

A separate bounded, actual OpenAI connection test passed at
`2026-10-09T21:59:05Z`, using the existing gpt-6-luna selection. Current material
approval, actor binding, runtime dependency hashes and cleanup readiness passed
before and after that request. The original approval time was preserved. Existing
unresolved history and queued/running jobs remain; this is not a global idle claim.

Safeharbor's matching runtime and schema, final paired readiness, private signing
and installer delivery remain separate pending stages at this checkpoint. Frank
owns installation and live browser/desktop acceptance; source and server results
do not demonstrate installed laptop behavior or full Codex-equivalent capability.

### Actual paired readiness and restored services — October 9, 15:26 Pacific

Both deployed backend releases now have an actual bounded provider connection result: Milepost `d749cd03674e7a13982296f28c5155f323fd67e4` at `2026-10-09T21:59:05Z` and Safeharbor `c0bab8901e7fbfcb25275dfa7696a9b7c66c93e0` at `2026-10-09T22:24:59Z`. Each made one provider request and passed as the actual application user with OpenAI / gpt-6-luna / Low, selection revision 4 and credential version 1. The genuine current material approval remains decision 62 at `2026-10-08T16:19:48Z`; these checks did not create a new approval.

Safeharbor's exact forward installation, feedback schema, retained history, three root-defined feedback triggers and original-state restoration were reviewed in full. All 95 files in its final evidence index independently match their recorded sizes and SHA-256 digests. Accounts, web configuration, background launchers, cleanup timers and scheduled reports were restored; the executor's normal SSH process exited successfully and its physical release custody was absent at `2026-10-09T22:17:29Z`. No recovery overlay was invoked.

Safeharbor's application user cannot inspect full root trigger definitions. The final readiness checker instead consumed the separately reviewed, protected 30-field root schema proof from `2026-10-09T22:09:46Z`, with its existing 1,800-second freshness check passing before and after the actual provider call. That proof describes read-only inspectors, not the separate feedback migration. Current actor binding, runtime file pins, material approval and cleanup readiness passed. Signed-in portal identity and enabled chat controls were observed separately through the supported browser at `2026-10-09T22:19:34.753Z`; no computer task or laptop acceptance was performed.

The main coordinator's paired evidence digest is `0300e20d54e04fb92879cdea9fce0e5fb5c29dc7f6c4fd609fdc27adc5472357`, reviewed at `2026-10-09T22:26:08Z`. The readiness helpers certify their explicitly pinned components; separate executor receipts establish complete deployed release identity. Milepost job 4446, queued/unknown work and the held security claims remain preserved. The separately owned ID catalog segment, private signing, delivery and Frankie's live testing remain distinct outcomes.

### Private Full 1.26.14 signed and independently verified

Private signing run [38000102174](https://github.com/Seckcey/8westit_webapp/actions/runs/38000102174) succeeded at `2026-10-09T22:39:49Z` from trusted main `f9a848ba1dd1d77dfbd4d994eff1e14df664ae1d` and the reviewed Claude companion candidate `d749cd03674e7a13982296f28c5155f323fd67e4`. The companion, portable runtime and Windows fixture trees retain Claude W7's accepted implementation; the sole companion difference is version 0.1.9 to 0.1.10. Claude W9's bounded backend correction is retained. Codex supplied the release version and private controller bindings.

| Release part | Verified identity |
| --- | --- |
| Agent | 1.26.14, source d749cd03674e7a13982296f28c5155f323fd67e4 |
| Companion | 0.1.10, same source |
| Private Full MSI | 1.26.14.0, x64, 116887552 bytes |
| Milepost runtime | d749cd03674e7a13982296f28c5155f323fd67e4 |
| Safeharbor runtime | c0bab8901e7fbfcb25275dfa7696a9b7c66c93e0 |
| ID catalog runtime | daf40d67203d64a043c2e3adc7313d4c603eadd7 |

The MSI SHA-256 is `1396c8966b56b4f077386c57373c15437b7b56b8efbe720f917631679dab9dfd`. MAIN independently checked the actual downloaded Agent, Companion and MSI signatures: all Valid, timestamped, published by 8 West Ventures, LLC, with leaf thumbprint `B3567B019D5736855E5682C9184E4227979925A0`. Full and native source archives match the reviewed pins. Read-only MSI extraction verified all 11 packaged files against the signed/downloaded files and retained receipt, including the pinned OpenAI runtime, license and notice. No installer was executed during verification. The independent evidence digest is `3a61c479e8d1b1960d4ca24f409863d821345835ddc40364929edc562869a829`, measured at `2026-10-09T22:41:56.3440957Z`.

ID catalog exposure followed both compatible consumers. Its 313 tracked files match the candidate, all three contracts match `9a8dfa1bcb347924307e9abf9593efa7fb4901540f3b23e071c981b40a3a8f05`, and the current Luna / Low / revision 4 selection, credentials and original approval remain unchanged. The executor restored the original timers/services and physically released its own custody at `2026-10-09T22:33:23Z`; all 16 evidence-index references independently match. Recovery retains the actual previous 853139 release; inverse order restores ID exposure before incompatible consumers.

Final trusted-main CI [38000035552](https://github.com/Seckcey/8westit_webapp/actions/runs/38000035552) succeeded at `2026-10-09T22:47:18Z`, with its selected Windows build, ConPTY and Authenticode checks passing. Unselected jobs are recorded as skipped. Earlier full candidate/backend checks remain separate evidence. The closure changes only signingAuthorized to false and the other three authorization fields to null, exactly restoring the pre-activation policy bytes. Source inventories, historical approvals, payload and signature checks remain intact. The repository stays PRIVATE after the release by Frankie's explicit instruction.

The existing laptop owner completed unchanged private file delivery to `C:\Users\FrankGonzalez\Downloads\Westy-Full-1.26.14-38000102174.msi` on 8WV-FRANKIE at `2026-10-09T22:54:24.7998603Z`. The transfer exited 0; the destination's 116887552 bytes and SHA-256 match the independently verified installer. Its actual signature is Valid and timestamped with the same publisher/thumbprint, and read-only MSI inspection reports 1.26.14.0 / x64. The local receipt is `C:\Users\FrankGonzalez\Downloads\Westy-Full-1.26.14-38000102174-receipt-e430857e82d24ddbaff0d8c6ae52f0a2.json`. Executed is false.

Frankie owns installation and browser/Notepad, connection, Stop/task-end control and repair acceptance. The accepted backup remains sufficient. Installer/source/runtime readiness does not establish those physical results or complete Codex control parity. Existing failed tests, unknown outcomes and job 4446 remain preserved; no additional backup or broad acceptance run was started.
