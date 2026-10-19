# Milepost — Authoritative Product Roadmap

> **October 18, 18:22 Pacific — `241f569` cold-window attempt held and recovered; runtime remains `09e5c2ad`; releases on hold:**
> Frankie approved releasing main `241f569` (push CI
> [39176127307](https://github.com/Seckcey/8westit_webapp/actions/runs/39176127307)) through the R2 cold
> window, plus a separate root-installation gate. The root profile, which still described the host before
> October 16, was refreshed (SHA-256 `a2b91b7500c6014ff5e61fa127befff96a1e3009f21f69979fb8150b5b285768`; the
> prior copy is kept root-only), and an accepted current-source undo package for `09e5c2ad` was installed beside
> the October 16 one (`source-09e5c2ad.tar`, 19,404,800 bytes, `21dd0790…`; all 474 live leaves matched).
> Artifact: 120,169 bytes, SHA-256 `4725aca13767abc76377bf10cc8aae6761505451e9e6d4e58e1f2b5b9316005b`,
> 12 changed and 0 deleted. Operation `2ee808849fb2d240142f4ba72283349b` applied the 12 leaves in 43 seconds;
> the carrier's loopback acceptance (plain HTTP) then received `301` from Milepost's HTTPS redirect. The
> preselected independent inverse restored all 12 leaves, but its public check received `503` because the
> inverse does not restart the app's PHP-FPM, so the final receipt is `HOLD` (phase `inverse`, receipt SHA-256
> `90f9e70d48c3fc51a7893dd0a1850088a498f829c8921a7afcac5b9ca31b335b`). With Frankie's approval, custody was
> released by owner disposition; `8west-php-milepost.service`, cron and the six timers were started; and the
> carrier's `/run` drop-ins and active marker were cleared. Verified afterwards: state and all 474 leaves equal
> `09e5c2ad`, `config.php` unchanged, login `200`, cron and timers running on their own schedules (nothing
> replayed), and no FastCGI errors after 01:21:45 UTC. Milepost was unavailable from 01:04 to 01:22 UTC; the
> other sites were in maintenance for about one minute. Frankie is holding the Milepost, Safeharbor and Mac
> agent 0.6.0 releases until the repository simplification work provides a simpler deploy path. Details and
> the carrier defects found: [private runtime record](security/PRIVATE_RUNTIME_ISOLATION.md).

> **October 16, 19:07 Pacific — deployed; normal runtime accepted; provider/customer acceptance pending:**
> ID corrected only the stale existing cleanup User/Group, tmpfiles/fixed-receipt
> ownership and eleven known onboarding `runuser` role bindings under stock
> locks. No source change or manual job run was performed. Both cleanup jobs
> then completed two natural scheduled runs with exit `0`, `Result=success` and
> `healthy=true` under the existing two-success rule. Onboarding also completed
> naturally with exit `0` and `Result=success`. The three earlier failures below
> remain retained; the before capture had no prior `Result`, so they are not
> labeled pre-existing. Correction callers and locks are closed.
> Current receipt SHA-256:
> `9ade6e3e29d31b70536dcea0c2e35340570a09ec9ea5074d7082e92f08f6b3e1`.
> Runtime `09e5c2ad`, the passing web acceptance, original recovery inputs and
> canonical `UNKNOWN` are unchanged. Frankie owns pending provider/customer
> acceptance. The [release closeout and addendum](https://github.com/Seckcey/8westit_webapp/pull/724#issuecomment-6228278589)
> link the original deployment snapshot and genuine scheduled recovery.

> **October 16, 19:01 Pacific deployment snapshot — three failed producers:** ID's final
> manual-forward receipt records all four private PHP-FPM runtimes active and
> all five existing real public HTTPS checks passing with their expected markers
> at 18:59:05 Pacific. Application APPLY work, the manual Website current-link
> flip and its twelve rows, and both application commit commands completed.
> Milepost committed runtime `09e5c2ad` at 18:58:34 Pacific. Cron and the six
> previously active timers were restored; Safeharbor's reporting schedule is
> active with its new release/artifact/config binding and unchanged original
> delivery evidence. Missed ticks were not replayed; no new canary email or
> report was sent.
>
> Three resumed jobs returned exit `1`: `8west-desktop-cleanup@milepost.service`,
> `8west-desktop-cleanup@safeharbor.service` and `8west-suite-onboarding.service`.
> Their causes and pre-existing-versus-regression status remain unqualified;
> native failures are retained, with no forced replay. Passing web routes do not
> make the overall outcome fully healthy. The intended Website processor ran
> normally as UID/GID `1605`; A91 attempt 1 remains `rc=3 / base_mode`, while the
> separately authorized attempt 2 returned `rc=0 / worker_read=1`. No additional
> private installer invocation or investigation read/hash is claimed.
>
> Original custody exited naturally. The same-owner successor acquired and
> released all nineteen genuine locks; both application commits returned `0`,
> and its native caller exited `0` and was reaped. Final custody closed at
> 19:01:05 Pacific, with no ongoing release lock or caller. Accepted-source
> archives, inverse metadata and the original Website same-filesystem retained
> link remain available; this is preservation, not a claim that rollback ran.
> ID's `manual-forward-release.json` receipt SHA-256 is
> `4e3dd4f740fe4245debfa8aa8225d6517c8ba55f539f2ef72cf8d3305f8b9392`.
> The [PR #724 release closeout](https://github.com/Seckcey/8westit_webapp/pull/724#issuecomment-6228278589)
> records the native handoff and outstanding producer disposition.
>
> Milepost's committed runtime remains `09e5c2adbc5699c484bd8d2b20351fb9ef633b15`.
> PR [#724](https://github.com/Seckcey/8westit_webapp/pull/724) merged as
> `71335650da824d131928211adff015b75cbfc448`; its application, deployment-tool,
> test and CI bytes equal the retained candidate. All twenty main CI jobs passed
> in [38982557194](https://github.com/Seckcey/8westit_webapp/actions/runs/38982557194).
> This does not label `71335650` as the deployed runtime revision.
>
> Frankie explicitly approved a **one-release-only** exception to the protected
> GitHub publication method: the existing direct-root canonical entry and Milepost
> cold adapter may publish the reviewed package. No GitHub deployment workflow ran
> for this publication. The canonical controller's `UNKNOWN` result remains
> unchanged; the actual manual continuation and its native results are separate
> evidence for operation `fe6a424b14cc46c19f2d796b9d81aa3a`. Website's private
> HTTP `301` remains unqualified; its two actual HTTPS routes passed `200` with
> markers. The generic cross-filesystem current-link flip defect is a known
> follow-up, with no source fix or additional test cycle in this closeout.
> Provider/customer acceptance remains **pending with Frankie** and is not a new
> agent test gate. The candidate and failed guest records below remain historical.

> **October 16 Suite v2.1 runtime/cache candidate — production pending:** the
> [offline renderer and cold adapter](security/PRIVATE_RUNTIME_ISOLATION.md) are
> composed on main `6b1ce9601e661d8741dab8ce173708c43cc13489`, preserving its
> protected tooling and faster CI. The candidate includes the reviewed private
> cache source and same-author four-file shell corrections from `71464d9a`.
> Reviewed native source `d95cd3c1` adds the complete SNMP group port, protected
> runtime selection, both cleanup producer UID/GID pairs and exact peer-read ACLs.
> Local checks passed 124 native-operation checks and 36 selected repository
> tests; eight Linux/root-only cases were explicitly skipped. A separate Coastline
> copy passed all 19 Python cleanup tests with POSIX ACLs and no skips. These are
> component results; no guest or production transition was executed by them.
> The earlier isolated Coastline run on `15c09ff6` passed all five
> selected cold-adapter tests (no failures or skips) and all three shell syntax
> checks; all 1,821 exported source entries matched before and after. Qualification
> receipt SHA-256: `75b28a9b37c32e880c62efb3d913b1f9a28a0c4929c95f0c94e1cbba688b0e66`.
> Those results remain historical synthetic evidence. Cache component `d6bcf80e`
> passed selected CI run `38849603247`; combined source and required PR/main checks
> remain separately attributable. PR #724 head `09e5c2ad` passed all 14 selected
> Milepost CI jobs in run `38868797337`. The later joined guest run 123 ended
> **FAIL**, with two failures retained (reported summary `536/3/0/2`); it is not
> a clean runtime qualification. The Website `/` probe reached a static route,
> so an absent on-demand PHP worker was expected; a later actual PHP request
> supplied positive private-UID evidence. ID's session file was `1603:1603 0600`,
> but its Secure-cookie fixture used plain HTTP, leaving the exact cookie
> rejection unknown. The mailbox unit's `226/NAMESPACE` failure identified an
> absent denied directory; the release owner must create that empty directory
> as root `0700` only if absent before the actual release.
> The release lead authorized normal source integration using existing CI,
> documentation, review and branch gates, with these limits recorded. No new
> fixture campaign or factory execution is required for that integration.
> Production remains pending the existing coordinated package/runtime procedure,
> compatible inverse and actual HTTPS acceptance. ID owns the release sequence;
> its public package step must reach known terminal, dormant and reaped state
> and release custody before the private cold-window entry. Milepost does not
> deploy this source independently through the ordinary portal path.
> No production package, identity, handler, cron, configuration or database change
> is claimed by this source record. Provider/customer acceptance remains separate.

> **October 14 original inactive-event recovery:** the existing operator sent
> original outbox 14 / event `a634b21e-aa6a-4519-8d61-c55356e2c176` once at
> 07:24:14 Pacific. Milepost durably recorded HTTP 200; Safeharbor's exact
> inactive-v2 receipt and projection match the unchanged original payload.
> The signed-in new-ticket selector excludes `8WV-`, Email Intake and Milepost
> Intake. Both active-v1 history and the client record remain retained.
> See the [recovery receipt and immutable-history boundary](deployment/ORIGINAL_INACTIVE_EVENT_RECOVERY_2026_10_14.md).
> No new event, canonical rewrite, route/configuration change, bulk dispatch,
> hard deletion or endpoint action occurred. Historical delivery uncertainty
> is preserved; this closes the named original-event case only.

> **October 14 paired personal YOLO release:** Safeharbor's capability-gated UI
> was released first, followed by protected Milepost deployment
> [38576960497](https://github.com/Seckcey/8westit_webapp/actions/runs/38576960497),
> installing `a0c709ba9021e7b6c0fa2d3b10a0446a5b2129fc` at 07:03:00 Pacific.
> Pre/post audits passed; all 466 live files match, configuration is unchanged,
> and the actual compatible predecessor backup is verified. Personal YOLO is
> enabled by default for eligible reviewed user commands; an explicit OFF choice
> persists. Signed-in default/OFF/reload/restore acceptance passed, and the existing
> isolated database fixture passed 303 assertions including older-client omission.
> See the [runtime receipt and rollback floor](deployment/PAIRED_YOLO_RUNTIME_RELEASE_2026_10_14.md).
> The earlier [compatibility predecessor receipt](deployment/YOLO_COMPATIBILITY_PREDECESSOR_RELEASE_2026_10_14.md)
> remains historical evidence. This release changes no native package, schema,
> configuration or provider/device state and does not close physical acceptance.

> **October 13 current Windows publication:** the
> [normal 1.26.22 receipt](deployment/NORMAL_WINDOWS_12622_RELEASE_2026_10_13.md)
> records Agent 1.26.22 / MSI 1.26.22.0 / Companion 0.1.18, signed source
> `40d28cfc`, normal signing `38476663325`, catalog `3db5f83…` and
> configuration `955c8bf…`. Publication completed at 16:06:56 Pacific;
> the existing CLI installer drift check passed at 16:07:18. The full native review,
> required CI, final versioned 602-assertion private UI fixture and signed-media
> verification passed. The approved renewed certificate was added while preserving
> four old pins and mandatory signature checks. Fleet-wide rollout remains false.
> Actual portal source was observed as `8ce15b43`; native publication changed
> no portal or real-time source. **8WV-FRANKIE installation and physical acceptance
> remain Not performed / Needs testing**, including all-monitor glow, input/focus,
> Stop/hotkey/lock removal and actual screenshot exclusion.
> Companion includes blue control glow on all monitors; this is published payload
> content, not a claim of physical acceptance. No device job, next development,
> provider diagnosis or new worker is assigned by this receipt.

> **Historical October 11 Windows publication and stopping point (superseded above):** the
> [normal 1.26.21 receipt](deployment/NORMAL_WINDOWS_12621_RELEASE_2026_10_11.md) records
> Agent 1.26.21 / MSI 1.26.21.0 / Companion 0.1.17, signed native source `ede94f2`,
> normal signing `38183099769`, catalog `0ef6610…` and configuration `e4060b9…`.
> MAIN published at 17:14:07 Pacific; the existing `www-data` serving check passed at 17:14:37.
> Fleet-wide rollout remains false. Actual portal runtime is `40473617`; real-time runtime is `2b71fb0`.
> Browser and Notepad owner retests **failed unchanged before publication**; a 1.26.21 installation
> was not observed. Both actual customer delivery paths and SYSTEM/open-app/rollback acceptance
> remain **Not performed / Needs testing**. Finish this release and stop; no further Cua diagnosis,
> implementation, retesting, next release or new worker is assigned this round. Branding/ID/Coastmark
> schema, keys, enrollment and consumer binding were not activated by native publication;
> deferred branding and remote-provider runtime prerequisites remain deferred.

> **Historical October 11 portal telemetry repair:** protected deployment
> [38169469258](https://github.com/Seckcey/8westit_webapp/actions/runs/38169469258)
> applied portal source `40473617d4f39de8f7c17782dad406a1f91b53cd` at 12:47:44 Pacific.
> At that checkpoint, the measured portal input was
> `40473617d4f39de8f7c17782dad406a1f91b53cd`; it is historical, not a current
> release input. The October 13 observation above supersedes that current-source claim.
> This is not a native-publication instruction or new work assigned this round.
> The deployed helper now returns the expected browser WebSocket URL without the PHP warning.
> [Runtime evidence and remaining acceptance](ENDPOINT_LIVE_TELEMETRY.md#october-11-portal-repair-deployment)
> separate that readiness from Frankie's visible one-to-two-second streaming, which remains pending.
> At that portal-repair checkpoint the [1.26.20 package](deployment/NORMAL_WINDOWS_12620_RELEASE_2026_10_11.md)
> was unchanged. The later native 1.26.21 publication above leaves this portal runtime at `40473617`.

> **October 10 normal Windows 1.26.19 release:** the
> [published release receipt](deployment/NORMAL_WINDOWS_12619_RELEASE_2026_10_10.md) records
> exact source, CI, normal signing, paired runtime prerequisites and serving proof. Agent 1.26.19
> and Companion 0.1.15 are published; fleet-wide rollout remains disabled for the temporary Frankie
> test phase. Both real customer delivery paths **need testing** before acceptance is complete.

> **September 24 IT 365 closeout:** [current stopping point](IT_365_STOPPING_POINT_2026_09_24.md)
> records enabled onboarding, accepted releases and remaining work. Earlier dated
> checkpoints below retain their original evidence; they do not override this activation.

The operational Bitdefender scope includes customer creation and mapping, package creation and review, deliberate admin/tech single-computer installation, provider verification and durable creation results. See [the operations runbook](BITDEFENDER_OPERATIONS.md) for capability/role boundaries and release records. Incident/Event Push reporting is outside this closeout. Automatic fleet installation is prohibited.

**This is the single authoritative roadmap.** It records founder-approved product decisions and phase
status. Status prose does not live in `CLAUDE.md` (which holds only permanent rules and gates); it lives
here, with evidence. When a phase's status changes, update this document.

Last revised: 2026-10-18 Pacific.

### Mac Remote In M2 and Westy Companion for Mac — merged; not deployed or released

Frankie's 2026-10-18 decisions: finish RustDesk for Macs, let the agent set the unattended password
automatically, keep a successful unattended test valid until the Mac's setup changes for up to 30 days,
and bundle a chat-and-remote-setup Westy Companion with the Mac agent. With Frankie's approval the Mac
agent 0.6.0 code, portal policy, chat-only Mac pairing, companion app, installer bundling and companion
release tooling merged to `main` on 2026-10-18 as `43b502d81271b2974c25becfb88872edecc27503`
([PR #728](https://github.com/Seckcey/8westit_webapp/pull/728)). On head `249e5f6` the PR run
[39116720670](https://github.com/Seckcey/8westit_webapp/actions/runs/39116720670) and a full manual run
[39116722356](https://github.com/Seckcey/8westit_webapp/actions/runs/39116722356) passed, including the
native macOS job that builds and tests Westy Companion, and push-to-`main` CI
[39119817883](https://github.com/Seckcey/8westit_webapp/actions/runs/39119817883) passed on the merge commit.
Safeharbor's Mac guidance merged as `53c9fbb` ([Seckcey/8_west_helpdesk#242](https://github.com/Seckcey/8_west_helpdesk/pull/242)).
Nothing is deployed: no protected portal release ran, Safeharbor is not deployed, nothing is signed or
published, and no Mac runs this code. Remaining before customer use: a protected portal release and a
Safeharbor deployment, signed and notarized 0.6.0 agent and companion builds published through the
protected Mac release tools, physical-Mac lab evidence, and Frankie's client-by-client rollout
approval. Details:
[Remote In M2](MACOS_REMOTE_IN_M2.md) and [Westy Companion for Mac](MACOS_WESTY_COMPANION.md).

### October 7 pre-marketing work

The founder's thirteen requested improvements, implementation order, ownership
boundaries and acceptance criteria are tracked in the
[pre-marketing backlog](MILEPOST_PRE_MARKETING_BACKLOG.md). The current companion
connection repair retains its existing worker and release sequence. This planning
record does not claim the requested features are deployed or accepted.

The [UniFi account-sites and provider dashboard release](deployment/UNIFI_ACCOUNT_SITES_RELEASE_2026_09_25.md)
is live at `1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`. The protected migration is verified
with both new tables empty; the signed-in UniFi and Bitdefender pages render. Account-wide
Site Manager discovery still needs a permitted key and explicit site-to-client mappings.
Detailed UniFi Network inventory continues to use the existing per-client credential.

### UniFi Network customer connections — deployed; RPM live inventory verified

The first read-only integration adds customer-owned UniFi connections, network device and
connected-client inventory, firmware visibility, encrypted keys and explicit freshness states.
It supports multiple customers and consoles; RPM is the intended first live pilot. Cameras and
network-changing controls remain separate work. See the [integration runbook](UNIFI_NETWORK_INTEGRATION.md)
for scope, isolation tests, rollout and acceptance evidence. PR #545 is live at
`06e4351d8bfe27230b627ce1998d0c74eeccdb1e` through protected deployment `36086282808`.
The customer pages, encrypted store and scheduled reader are operational. Signed-in RPM and
Nexgen setup pages passed acceptance. RPM's owner-created key was supplied through the browser
and saved encrypted. The first automatic complete refresh succeeded at 2026-09-25 03:11:02 UTC:
three network devices, all online, nine connected clients and zero firmware updates available.
Only RPM is connected; other customers have independent setup available. The actual provider key
is RPM-scoped, includes Network and Protect, and never expires; Milepost uses only Network reads.

### Central private device read boundary — live owner canary verified

The dedicated read service shipped through PR #516 and protected release `35830723736`, and
remains unchanged in the newer Milepost release `d774a4e2e7d68557c4a8ba112983a68dae032b43`.
One explicitly selected owner is bound to 8 West Ventures, LLC through independent ID, Central
and Milepost records. Live reads returned exactly that customer's three active devices; another
customer's device, wrong ownership/version and tampered references were denied. Ordinary user
sign-in/MFA reached the same list, detail and refresh in Central. The user's existing suite-owner
role is preserved. This route creates no device action, ticket, invoice or provider call, and never
claims current protection from historical receipts. This is private read-only acceptance, not paid
Central readiness. See the [release record](CENTRAL_DEVICES_RELEASE_2026_09_23.md).

### Autonomous service first build — internal pilot active

Frankie authorized the first implementation toward unattended routine support.
The release adds sampled Windows performance diagnostics, database-service
discovery and bounded same-customer case recall to the existing Westy workflow.
Existing exact command approvals and independent recovery checks still apply.
The paired Safeharbor/Coastmark release adds covered-service completion without
invented labor or an extra invoice. See [scope and validation](WESTY_AUTONOMOUS_SERVICE_2026_09_14.md).
The September 14 release and activation record is historical. Fresh September 17
checks found two real cases: memory alert 640 escalated as ticket 614, and CPU
alert 644 recovered after diagnostics as ticket 618. Coastmark accepted one
covered-service completion with zero additional charge and no invoice. Neither
case proves an autonomous repair or customer-message delivery.

The next repair slice shipped as `4672b0e` on September 17. It connects the existing
exact-approved Spooler automation to
the case with shared durable device ownership, fenced delivery, one job per
attempt, sustained service monitoring, recurrence history, and the existing
covered-service outbox. Under Frankie's subsequent operational authorization,
the protected migrations and bounded activation completed at 15:58 UTC on
September 17. That application release was `02596e6` (PR #512). Coordination and
the exact-approved Spooler recipe are enabled only for agent 4, `8WV-FRANKIE`;
the existing daytime exclusion, human takeover, exact approval and recovery gates
remain in force. The service is healthy; no repair was run or verified.
See [repair scope, tests, current evidence, and remaining decision](WESTY_REPAIR_SLICE_2026_09_17.md).

The subsequent local/server investigation is complete: those four tasks ended,
no drill firewall rules remained, and their original results are unknown. The
closeout code shipped as `7135ab5` through PR #509 and protected release on
September 17. The signed-in page and deployed validator accepted the four actual
jobs and diagnostic evidence. PR #511 replaced the stalled native browser dialog
with a required acknowledgement checked by the server. Both the synthetic browser
test and the signed-in live closeout now pass. Four append-only receipts recorded
at 15:56 UTC say **ended; original result unknown**. Original job rows are unchanged,
no command was rerun, and closeout writing is off again. See
[release and acceptance](WESTY_JOB_RECONCILIATION_2026_09_17.md).

PR #512 also limits initial coordination to the reviewed computer while preserving
any durable execution fence after scope or ownership changes. The 38 pre-existing
queued jobs on three other computers remain unchanged. Coastline passed 91 actual
MySQL repair/closeout checks and 24 focused repository checks; PR and exact-main CI
passed. Ticket 614 remains `needs_human`, and both current cases offer no eligible
repair. Frankie still needs to review that handoff. A real autonomous repair and
sustained recovery remain unproven until a genuine authorized incident occurs;
customer-message delivery remains a separate unfinished slice.

### Bitdefender operational integration — closed out

Client mapping, package review, deliberate single-computer installation and provider verification
are accepted. An active tenant admin or tech can initiate installation; mapping remains admin-only.
The requester retains their actual role, and current authority is checked before job creation,
claim and final private-link delivery. No client mapping, page read or scheduled worker creates
installation jobs. Incident/Event Push reporting and invoicing are outside this approved closeout.
See [the operations and release record](BITDEFENDER_OPERATIONS.md).

#### Earlier workspace, client mapping and RPM acceptance milestones

The approved Atera-style direction now has a dedicated primary-navigation workspace, deployed as
`c9278787c83aeb584a52b8bef9089a382e2b2ea6` (PR #492) and verified signed in on September 13.
It provides product/package visibility, client/device access, deployment receipts and
license/usage evidence. The approved internal client connection pilot is now live at
`be4cd7170f361903afc8e454bda053b465744af9` (PR #494), with Gateway PR #14/migration 005,
the verified **8 West Ventures, LLC → 8 West IT** assignment and observed five-minute receipt checks
for `8west`. No customer billing or new endpoint deployment was activated. Client-aware installation
is implemented in PR #496 and Gateway PR #16, with the portal portion deployed at
`13be3e172ce85a892cf19f5132707792b4d79d35`. Frankie approved the exact activation packet;
Gateway migration 006, Milepost `bitdefender_customer_deployments`, and Gateway image `a34bdb4`
were activated with unchanged credentials/allowlists; the current runtime is recorded below. Signed-in client package/module reads and
computer review pass. Existing installation blocks reinstall; the later RPM acceptance is recorded below.
Product editing and security usage invoicing remain outside the operational closeout.
Automatic fleet installation is prohibited; a multi-computer deployment UI is not implemented. The reviewed scope and completed internal pilot are recorded in
[`BITDEFENDER_CLIENT_CONNECTIONS.md`](BITDEFENDER_CLIENT_CONNECTIONS.md).
Frankie approved **$15/device/month** as the standard Secure Plus selling price for AV/EPP, EDR
and MDR Foundations. The configurable **$5.70 supplier allowance remains provisional**, pending
current Rain invoice and bundle verification. Included components must not be charged twice;
no invoices or charges are authorized. See [pricing](BITDEFENDER_PRICING_OPTIONS.md).
The [client deployment slice](BITDEFENDER_CUSTOMER_DEPLOYMENT.md) adds isolated company packages,
immutable job receipts and provider reconciliation. Its migrations and Gateway activation passed;
Frankie subsequently selected **RPM-STEPH** and authorized getting RPM's prerequisites ready.
The native signed update to **1.25.2** succeeded at **2026-09-14T04:02:43Z**; that computer now
advertises `bitdefender_install`. Original updater config and MSI bytes were restored after the
single-computer opt-in was consumed. Fresh Defender telemetry reports real-time and tamper
protection enabled with signatures less than a day old before BEST installation. After signed-in
company verification, the qualified **RPM - 8 West IT** company and its Secure Plus workstation
package were prepared. Milepost connected RPM and installed only RPM-STEPH: receipt 6 / job 4353
**succeeded at 04:30:04 UTC**, with fresh licensed BEST, current product/signatures, AV/EDR enabled
and the MDR recommended workstation policy applied. MDR Foundations service is active; SOC response
and compliance are not certified by this evidence. The searchable client mapping directory,
setup/review filters and direct connection actions are deployed in PR #500, with the all-clients
report correction in PR #501. Signed-in desktop and phone-width acceptance passed; the directory
shows nine tenant clients, two verified connections and seven needing setup. Unloaded customer
reports now link to the exact client rather than claiming the computer is unlinked.
The initial mapping release `b6d16890b2eee52aa429cfa59be7337a524fbc32` is retained as historical
evidence; the current accepted portal version is recorded below.
See [mapping improvements](BITDEFENDER_CLIENT_MAPPING_UX.md) and the
[RPM-STEPH preparation record](deployment/RPM_STEPH_BITDEFENDER_2026_09_14.md).
Implementation scope, verification and runtime activation evidence live in
[`BITDEFENDER_WORKSPACE_IMPLEMENTATION.md`](BITDEFENDER_WORKSPACE_IMPLEMENTATION.md).

### Recent endpoints — deployed and verified

The founder-requested Home change replaces the right-hand Continue setup tile with
the signed-in operator's five most recently accessed, distinct, non-archived computers.
It reads existing `remote_open` audit records within both operator and tenant boundaries;
these record a remote-access handoff, not proof that the external session succeeded.
Each entry shows the computer, client, current page-load presence and last-opened time,
with links to the device and existing protected remote-access flow. Empty history and
unavailable history have separate messages. Setup remains accessible through the
summary, Add computer and receipt-bound first-run onboarding.

Local validation: 31 Home tests, 19 focused repository checks, PHP syntax checks and
Chromium template previews at 1440px and 390px passed, including dark mode, long names,
empty/error states, escaping and shortcut destinations. Preview navigation used stub
destinations and did not open an endpoint session. Linux PR CI passed 1,438 repository
checks with zero failures; exact-main CI `34409559541` passed all required lanes. Protected
pre-audit `34410322235`, deployment `34410420730` and post-audit `34410539970` passed.
Signed-in desktop and phone checks confirmed five endpoints in the exact live account-history
order, working device links, no horizontal overflow and no browser warnings/errors. The
read-only history query took 11.51 ms in the acceptance probe. Configuration and both signed
installer fingerprints were unchanged. No migration or endpoint session was performed.
See the [release record](deployment/HOME_RECENT_ENDPOINTS_RELEASE_2026_09_09.md).

### Historical accepted production and Westy MSP workflow

The current portal/native/real-time identities are recorded in the October 11 notices above.
This earlier accepted deployment checkpoint was `1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`;
Its historical input was `expected_current_sha=1cb227bfe009abbb4dbbb3613d52ccdd5c50d9f3`;
that retained marker is not a current deployment instruction.
The preceding production revision `144ee6666a936eb1a88459ba3ef7b5eff495fcd0` and the
earlier `ccc8f72c1372afb0607b9a3b992912cfd52371a1` are historical. That
release's CI, protected migration/deployment, zero-delta post-audit and live checks are in
the [release record](deployment/UNIFI_ACCOUNT_SITES_RELEASE_2026_09_25.md).
The [Linux command correction](deployment/LINUX_COMMAND_CAPABILITY_FIX_2026_09_24.md) shipped in
PR #539 as Linux 0.2.2-1. Actual isolated command job 6676 passed, and signed upgrade job 6683
successfully advanced Coastline directly from 0.2.0 to 0.2.2 with its identity preserved.
Exact-main CI `36027944020`, pre-audit `36029022584`, deployment `36029119419` and post-audit
`36029248110` passed. Both architectures and signatures are verified; Mac pins and bytes,
signing trust and tenant 1/client 2 scope are preserved. The temporary override is retired and
packaged helper startup is verified. Small boot-volume disk alert thresholds remain
follow-up tuning. The preceding helper/trend correction `b5f429e5ca7b9b7f88401f21283801c001d49520`
and customer revision `0b73c9e33008b7a5f1bb3b84c404ed9ff7efcc1d` are historical.
The [customer operations release](CUSTOMER_OPERATIONS_2026_09_24.md) adds setup-link
enrollment receipts, guarded same-customer reenrollment, customer monitoring inputs
and two additional guarded repair recipes. PR #533 initially shipped as
`38c736ee759b26f493dc95d79b7361bee8d7a87d`; PR #536 corrected Windows inventory
freshness to match its six-hour reporting cadence. Both releases passed exact-main
CI, protected deployment and post-audit. Signed-in customer/setup reads passed.
Customer settings were not changed, new repair recipes remain off, and genuine
enrollment/repair acceptance remains a separate named-customer operation.
The preceding portal revision `951983db7d392d3f54dc587b6553aa9da2adfd56` is historical.
The [native operations release](deployment/NATIVE_DEVICE_OPERATIONS_2026_09_24.md) shipped Linux 0.2.0-1,
Mac 0.5.0 and Android enterprise/enrollment/policy/action workflows in PR #532. Exact-main CI,
both protected migrations, deployment and post-audit passed; the four published artifacts and signatures
were verified using the live service identity. Native management is enabled only for tenant 1/client 2,
8 West Ventures, LLC. The owner has since installed Linux 17 at 0.2.0; its helper startup correction
and native job/service/recovery acceptance are tracked by the device-agent task. Mac 9 still requires
the first local upgrade and physical acceptance. The new Linux collector was exercised read-only on Coastline; this is
not installed-helper acceptance. Android requires the owner's Google admin binding, quota approval,
upstream callback-log verification and real enrollment. Native/Android page and device acceptance
remain tracked separately in that release record.
The previous revision `a38f1d80e5e2ea4260eb3a285d6eafa24d6378d7` is historical.
That [combined device-agent release](deployment/DEVICE_AGENTS_RELEASE_2026_09_24.md) published and enabled
Linux amd64/arm64 installers, published Mac 0.4.0 health inventory, and deployed Android inventory setup.
Protected post-audit passed. Google's pilot credentials authenticated; enterprise creation, quota approval
and enrolled-device acceptance remain pending. Coastline passed Linux 0.1.0 installation, enrollment,
continuing heartbeat, inventory and signed-in health-page acceptance on September 24 UTC. That installed
service remains running and enabled at boot; this earlier evidence does not accept the new 0.2.0 operations.
The previous production revision `a06988d38871442f3633d0d7cd90ff9d6c72f7d3` is historical.
The managed-client and per-MSP integration releases are deployed and enabled;
[activation evidence](SUITE_INTEGRATION_ACTIVATION_2026_09_23.md) records exact CI,
protected deployment and scheduled/signed-in acceptance. The preceding release below remains included.
The [Ignore, Bitdefender creation and client-deletion release](deployment/ATTENTION_BITDEFENDER_CREATION_RELEASE_2026_09_23.md)
passed exact-main CI, protected migration/deployment and post-audit. Ignore supports occurrence,
device and client scopes with Restore; Bitdefender supports customer creation/mapping, package creation
and durable results. Clients without assigned computers can be removed with their setup keys atomically.
Security Gateway is `e57a5d8000f933e51b965d58f0ccbd12931b5626`; its additive migration 007 and
independent creation identity are enabled for `8west`. Frankie owns live hands-on acceptance.
The preceding portal release was `4fc7212fa0782228fdd910c9f2b8724c943effb2` (Central foundation).

The earlier `a0fe25cf74b0f44cb2ef85c93b69ec35473127c5`
[Anthropic federation release](anthropic-federation-release-2026-09-22.md):
exact-main CI, protected deploy and live structured provider checks passed;
signed-in acceptance awaits fresh MFA. Existing repair gates are unchanged.
The immediately preceding repair release was `02596e63919ce4871baeb46c38d704642c0fca49`.

Historical internal pilot source: `f17c5b0dd23dcde6c28d6f3b2b12081fdfdb5c04`.
The internal Westy pilot (PR #505) passed exact-main CI `34822947967`, pre-audit
`34830011796`, deployment `34830200158` and final audit `34831690179`.
Exact computer authority, protected provider/config updates and live acceptance
are recorded in [the pilot release](WESTY_INTERNAL_PILOT_RELEASE_2026_09_14.md).

The preceding `db272dde6bc2009613469660f49b732db2ffd67e` is the historical
admin/tech Bitdefender operational closeout (PR #503). Its exact-main CI
`34810464984`, pre-audit `34811019612`, deployment `34811169114` and post-audit `34811246343` passed.
Signed-in acceptance and fresh provider reads confirm RPM-STEPH remains licensed/current with
applied policy and active AV/EDR. No additional installation job was created. At that checkpoint the Gateway was
`ee912c48d42a5f964421c9d59f618091f757236a`; migration 006 remains applied, with no new migration,
configuration, credential, allowlist or agent change. Full evidence, role boundaries and rollback
are in [Bitdefender operations](BITDEFENDER_OPERATIONS.md).

The previous mapping/report release `144acd2a25daf33f0862921ec4d5fe6f9d0cbf3e` (PR #501), main CI
`34807341950`, pre-audit `34807495753`, deploy `34807562435` and post-audit `34807618432`,
is historical. Its [mapping acceptance](BITDEFENDER_CLIENT_MAPPING_UX.md) and original
[client deployment record](BITDEFENDER_CUSTOMER_DEPLOYMENT.md) retain their dated evidence.

The earlier `f328e20c6a698e619f6b062eec10f71c81b128b9` is the 8 West ID identity release
(PR #489: the account menu shows the 8 West ID
name, email and profile picture; `img-src` widened by exactly `https://id.8westit.com`; see
[`SHARED_SUITE_UI.md`](SHARED_SUITE_UI.md)), accepted on 2026-09-13 through protected audit
`34762877593`, deployment `34762921089` and post-deploy audit `34762966346`; `migration=none`, no configuration,
database or agent change. Previous production `bb6670ffb44fe4ec9d2b9c03b31bb165b617658a` (the suite
placement release PR #478, protected audit `34746474107`, deployment `34746530050`, post-deploy
audit `34746580090`) and, before it, `1e688acc09065f498fa3b5de63bd80c438185379` (Bitdefender 2D,
deployment `34741987861`) are historical.
The Bitdefender 2D release passed five protected deployments on 2026-09-13, each
superseding the last, all now historical: `34733854194`
(`bb9f835e496bc6f526173f637486cce4aadd5c4f`), `34738654032`
(`cb5679fbb3111357e419a081f1ddb35a6af7ac2b`), `34739869553`
(`9f4f68f211b5e924b26287aa07f7e78f3270c5c6`), `34740927589`
(`6093d040a4779ac859b3aa91d0bdf72ff5f7644c`), `34741987861`
(`1e688acc09065f498fa3b5de63bd80c438185379`); the migrate-only run was `34731186096`. Earlier
`63abc90240156bdc5e6684f64eb139d6f7dbdc52` (Home recent-endpoint release, protected deployment
`34410420730`) is historical.
Previous production `6808dc10eecc641d479dd2271e816bb023cf3d3f` is preserved as historical
release evidence.
The preceding founder-approved workflow migration and application release
passed protected run `34174528232`; the subsequent phone inventory correction
passed exact-main CI `34175646700` and deployment `34176074284`.

Westy now has the deployed alert-bound troubleshooting, exact-command approval,
signed Safeharbor ticket ownership/takeover, fresh recovery checks and reviewed
Coastmark billing integration. Safeharbor, Coastmark and Control Panel approved
releases are also live. The September 14 workflow and covered-service gates are
active only for the reviewed internal pilot. A live read-only commissioning job
passed; no real incident has been repaired, closed or accounted for yet.

See [production evidence](WESTY_PRODUCTION_RELEASE_2026_09_08.md),
[workflow guide](WESTY_MSP_WORKFLOW.md), [suite sweep](SUITE_UX_SWEEP_2026_09_07.md)
and [pilot runbook](FIRST_MSP_PILOT_RUNBOOK_2026_09_07.md).
Billing uses actual approved Safeharbor technician time and the customer's
Coastmark agreement. Westy's elapsed time is not automatically billable.
The September 14 pilot supersedes the earlier invoice-review proposal for
covered routine work: it records $0 additional service under the internal plan.
Invoice posting and sending remain disabled; the covered-service receiver
creates no invoice or invented technician time.

### Previous branding release — 2026-09-07

The cursive branding release `ce25e36c011d4f404171e1dc3f05122f34c73960`
is historical. PRs 462–464 introduced artwork, phone drawer repair and cache
refresh; exact-main CI `34091798962`, deployment `34091974124` and signed-in
desktop/390px acceptance passed. These assets are retained in the current release.
See [branding evidence](branding-refresh-2026-09-07.md).

Historical intermediate branding releases: artwork
`27b4a40434b46eeb55887eee764d5604a2574cad` (deploy `34090090533`) and drawer
fit `f9add4541376f3340d14fb9d9b766154adb9ce67` (deploy `34091191726`).
The approved workflow application initially deployed as
`ba4d9c4bc082db8a749a57abb58d9d3da1442f43` in run `34174528232`, before
the current phone correction. These are retained historical release identities.

### Logbook diagram consumer update — 2026-09-06 UTC

Logbook's network/workflow editor is deployed at `053c0ab26d4e9dd65c11292094881a4133eeaca8`;
see its [release evidence](https://github.com/Seckcey/8_west_logbook/blob/main/docs/evidence/diagram-editor-release-2026-09-06.md)
and [user guide](https://github.com/Seckcey/8_west_logbook/blob/main/docs/operations/diagram-editor-guide.md).
Users can start from customer records, link shapes to accessible records, save
versions and export drawings. Refresh reads Logbook's documented records; it
does not request Milepost discovery, change device state or prove connectivity.
Milepost's [schema-2 read contract](MANAGED_CUSTOMER_DIRECTORY.md#logbook-read-contract-v2),
stable tenant/customer identities and existing source scope remain the boundary.
This is a consumer documentation update; Milepost's application release and
protected deployment baseline below are unchanged.

### Previous stopping point — 2026-09-05

- **Coastmark device-count source — deployed, activated and accepted on 2026-09-05.**
  Production then ran `993ffa71899ab520918ce195970bb81c31057d8e`, now historical.
  The current branding release retains this source and its activation.
  PR #429's shared SNMP config-write lock and PR #456's dedicated signed billing snapshot
  shipped together: exact-main CI `33952376469`, pre-audit `33952829350`, deploy
  `33952906122`, and post-audit `33953204491` passed. Three application files changed,
  none were deleted, and no migration ran. A separately approved protected config change
  enabled only the billing channel for verified local tenant 1 / suite tenant 1 (`8west`).
  Signed live acceptance returned the genuine Lifestyle count of zero, refused the same nonce
  with 401, and refused an unknown customer with 404. Counts cover currently enrolled,
  non-archived agents, including offline computers; Coastmark owns rates, frozen billing
  evidence and draft invoices. This source does not reconstruct historical monthly usage.
  Documentation-only main `43f7c25` did not replace the deployed state marker. Evidence:
  [billing source release](deployment/COASTMARK_BILLING_SOURCE_RELEASE_2026_09_05.md).
- **Guided staff experience — deployed and accepted on 2026-09-05.**
  PR #453 brings the approved Home and Add computer concepts to production for
  staff with little IT experience: simpler navigation, real-data Home, prominent
  Add client entry, reviewed client creation with return to setup, three-step
  computer setup, current-work/history separation, Reports, and clearer Alerts,
  Automatic fixes and Security views. Existing fleet controls, tenancy, identity,
  immutable delivery, permissions and action gates are preserved.
- `1b62e3e4bfceeb4fa269274fe3cdc260083de64a` is now historical.
  Exact-main CI `33947780254`, protected audit `33948138835`, deploy
  `33948178744`, and zero-delta post-audit `33948245029` passed. The release
  changed 30 application files with no deletions, migration, configuration change,
  installer replacement, switch activation or agent rollout. Authenticated live
  acceptance covered the everyday flows, existing Trueskil setup and report,
  Security detail, and 390px layout including open technical setup details.
  Other agents' worktrees and the installer repair were preserved. Evidence:
  [`MILEPOST_GUIDED_EXPERIENCE_RELEASE_2026_09_05.md`](deployment/MILEPOST_GUIDED_EXPERIENCE_RELEASE_2026_09_05.md).
- `39b2acadedb0ceecc18f69a57196388edc65e915` is now historical.
  PR #450 adds installer signing-policy drift detection, specific Windows verification failure
  stages, and double-click/automatic administrator-prompt instructions. Exact-main CI
  `33945137948`, protected audit `33945479563`, and deploy `33945544294` passed
  (`migration=none`, four production files, no deletions). The separately approved certificate-pin
  correction restored fresh enrollment; Trueskil enrolled on agent 1.24.0 and the founder confirmed
  successful installation. Bitdefender production files and configuration were preserved.
  Record: [`INSTALLER_SIGNING_POLICY_REPAIR_2026_09_05.md`](deployment/INSTALLER_SIGNING_POLICY_REPAIR_2026_09_05.md).
- `e58af585f3bdf201526af894c931635abb910b2b` is now historical.
  That was the Westy diagnostics follow-up Q&A release: PR #447
  (answers-only follow-ups on sessions closed `done` — the provider schema has
  no `probe_script`, so a closed session never re-opens probes; append-only
  `westy_diag_followups` table, capped at 20 per session). Exact-main push CI
  `33932645634` and combined protected deploy+migrate `33933151592` passed on
  2026-09-05 (`migration=westy_diag_followups`, the 27th protected migration;
  no separate audit run; backup receipt
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260905T003009Z-e58af585f3bdf201526af894c931635abb910b2b.sqyh0a`,
  migration receipt `milepost-migration-receipt-20260905T003003Z-e58af585f3bdf201526af894c931635abb910b2b.json`,
  verification `ok`).
- `fad0212961b96a760e10e07e20239cda49151686` (the Westy diagnostics picker
  fix: PR #445 — the session page's device picker selected no
  `capabilities_json`, and the capability check fails closed on the absent
  key) is now historical: exact-main push CI `33914307857`, protected audit
  `33915021540`, and protected deploy `33915094171` passed on 2026-09-04
  (`migration=none`; backup receipt
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260904T201318Z-fad0212961b96a760e10e07e20239cda49151686.gpugk5`),
  and the follow-ups release above superseded it on 2026-09-05.
- `83d10601ef83d65606e70db505bed9e9940faa51` (the Westy troubleshooter closeout:
  PR #439 merged as `535ba08c07648d2e3fc99153d3c46daa8a39b1a5` — EncodedCommand
  job runner, Phase 6.3 Westy diagnostics, Phase 6.4 real-time terminal — plus
  CI-pin fix PR #440, agent assertion harness 818 → 868) is now historical: it
  deployed on 2026-09-04 (exact-main push CI `33824489469`, protected audit
  `33824950980`, protected deploy `33825039292`, `migration=none`; backup receipt
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260904T011542Z-83d10601ef83d65606e70db505bed9e9940faa51.MWfRXG`)
  and the picker-fix release above superseded it the same day.
- `2657eff4dc7010164571c02ce3718fb441579d4d` (network push-install
  enrollment follow-through) is now historical: it deployed on 2026-09-01
  (audit `33466331251`, deploy `33466422560`) and the 2026-09-04 releases above
  superseded it. The 2026-08-31 revision of this section still recorded it as
  merged-but-not-deployed; the 2026-09-01 deploy makes that reading stale.
- Westy troubleshooter ACTIVATION state as of 2026-09-04 (the release above
  shipped the code; these steps turned the features on):
  - **Real-time terminal is live end-to-end.** The `milepost-rt` container on
    the Linode relay host (`173.255.206.232`) was redeployed with the terminal
    broker code (synced exact committed bytes of `realtime/backend`, hash-verified,
    `src.bak-20260904T070849Z` backup on the host). Post-redeploy proof: container
    healthy on BOTH required networks (`realtime_default` + `8westbio-lots_default`,
    the M15 rule), `/healthz` 200, `/term` answers 101 Switching Protocols on a
    WebSocket upgrade, fleet agents reconnected within seconds.
  - **Agent 1.24.0 is signed and canarying.** sign-release run `33848504197`
    (Azure Trusted Signing, `23e64baecd3714a6013c77668ac459774f075973`):
    `agent-template-full.msi` sha256 `7650753f…309a3`, lite `c9a7e6f1…3c06`, both
    signatures Valid with RFC 3161 timestamps. Templates installed at
    `/srv/8west/apps/milepost/current/installers/` (1.22.0 files backed up
    in place), `config.php` agent_update pins flipped (`target_version=1.24.0`,
    `fleet_wide=false`), installer drift check OK. Canary device
    **FRANKIE_DESKTOP (agent id 2)** self-updated and reports 1.24.0 with the
    `terminal` capability advertised (RT log `agent online … 1.24.0` at
    2026-09-04T07:33:14Z); PTSERVER (agent id 12) followed via per-device
    opt-in. **Fleet-wide rollout to 1.24.0 was then authorized by the founder
    on 2026-09-05** (gate-doc amendment): `fleet_wide=true`, all enrolled
    Windows endpoints below target update on their next heartbeat, and
    new-client installs remain per-client.
  - **Westy diagnostics storage is applied.** The `westy_diagnostics` migration
    was registered as the 26th protected migration (PR #443, merged `bf0483b`),
    server tools synced + hash-verified, and applied by protected migrate run
    `33857860687` on 2026-09-04 (audit plan `33857732546`; verified logical
    backup `milepost-dbbackup-20260904T092104Z-6fedfd5….sql`; receipt
    `milepost-migration-receipt-20260904T092104Z-6fedfd5….json`). Verified live:
    `westy_diag_sessions` and `westy_diag_probes` exist and are empty; all 3 user
    accounts are at `westy_permission='ask'` (the fail-closed default). The
    diagnostics surface is now functionally available to admin/tech users.
- Customer Service Tools PR #427 merged as
  `949210df5bf0e15249de84e6ab0b4423443ef05b`, was installed, and passed the
  controlled 8 West Lifestyle onboarding test. The temporary identity worker
  was turned back off after the test.
- PR #429 (SNMP config lock) merged as `0b91b6e3900e1978f7083f2bd3b26fc4b4cc9c49`
  and deployed in the billing-source release above; it did not enable SNMP polling or scans.
  PR #438 (Bitdefender Phase 2A controls)
  merged on 2026-09-04 as `5520895` and shipped inside the `e58af58` release;
  its activation is recorded under 6.1e below.

The older dated records below remain useful evidence. Where their release
status conflicts with this stopping point, this section wins.

### Earlier production context

Documentation ownership reconciliation: 2026-08-26 —
**Customer Service Tools ownership is reconciled across the 8 West IT 365 repositories.** Smarter Alerts v1,
scheduled-script custom metrics, and RS256-only suite-token verification are live. Self-Healing v2 and tenant
script sharing are live for both active tenants.
The passive verifier and event runner execute every minute. Both tenants have all 47 Built-in scripts, a
global production-signal policy, and four exact approved/enabled v2 rules covering three guarded repairs.
Production feedback showed that idle stopped BITS and Windows Update services are not outage signals; those
two monitors and their automations are now Off for both tenants, with their scripts retained for manual use.
Community publish/import/upgrade gates are on; the shelf starts honestly at zero publications until a tenant
shares its first real approved script. At that earlier checkpoint, production portal source was
`c1473d41a9eb2da38959b140bbadaaaf5f7aa776`. PR #400's durable Windows
service-monitor containment is merged and deployed. Pre-deploy audit `32757363504`, protected deploy
`32757587912`, and zero-delta post-audit `32757735212` all passed; the restricted receiver reported the exact
accepted source `a598bad9979177c4f7553769c10e314e53c0aab1`. PR #387 earlier merged the four-hour Windows transfer
window, explicit expired-ticket diagnostics, and private-relay viewer guidance. For that release, exact-main CI
`32556047632`, pre-deploy audit `32556411324`, protected deploy `32556446765`, and zero-delta post-audit
`32556536097` all passed. EC2 directly reported the exact accepted SHA, active Apache/MySQL, Git-identical runtime files,
and a live ticket TTL of 14,400 seconds. A fresh S16 laptop completed normal install/enrollment. The
Self-Healing/script-community schemas remain exact; one retained v2 policy/outcome lineage records the
successful canary. Its temporary automation and assignment remain Off, separate from the new global rules.
See the
[`installer production record`](deployment/WINDOWS_INSTALLER_TICKET_EXPIRY_HOTFIX_2026_08_21.md),
[`database-foundation production record`](deployment/SELF_HEALING_SCRIPT_LIBRARY_DB_FOUNDATION_2026_08_21.md),
canonical [`resume handoff`](SCRIPT_COMMUNITY_RESUME_HANDOFF_2026_08_21.md),
[`Frankie canary record`](deployment/SELF_HEALING_V2_FRANKIE_CANARY_2026_08_22.md), and
[`production activation record`](deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md).

### Westy troubleshooter closeout — phases 1, 6.3, and 6.4 shipped (2026-09-04; deployed)

PR #439 merged as `535ba08c07648d2e3fc99153d3c46daa8a39b1a5`; the CI-pin fix PR #440 merged as
`83d10601ef83d65606e70db505bed9e9940faa51`. Exact-main push CI `33824489469`, protected audit
`33824950980`, and protected deploy `33825039292` passed; production advanced from
`2657eff4dc7010164571c02ce3718fb441579d4d` (itself deployed 2026-09-01, now historical) with
`migration=none` and a verified backup. Test evidence: agent harness 868/868 (the pin moved 818 →
868 in `ci.yml` and four guard files via PR #440), realtime backend 82/82, portal suites
terminal_grant 59, capabilities 71, terminal 25, westy_perm 29, westy_diag 83, repo guards green,
and two-tenant DB isolation green (a fixture stub was added for `westy_diag_sessions`).

- **Phase 1 — PowerShell jobs run with full syntax.** The agent JobRunner executes jobs through
  `-EncodedCommand` instead of lossy single-line mangling, spilling to a temp file past 24k
  characters. Agent 1.23.0.
- **Phase 6.3 — Westy remote diagnostics loop with per-user permission levels (Ask first / Auto /
  YOLO).** Probe-policy classifier `portal/lib/westy_probe_policy.php`, permission model
  `portal/lib/westy_perm.php`, the loop `portal/lib/westy_diag.php` behind
  `portal/public/api/assistant_diag.php` (start/poll/approve/deny/abort), the UI
  `portal/public/westy_diag.php` plus the `account.php` picker, and migration
  `portal/db/migrations/2026-09-02_westy_diagnostics.sql` (`users.westy_permission`,
  `westy_diag_sessions`, `westy_diag_probes`). Spec:
  [`PHASE_6_3_WESTY_DIAGNOSTICS.md`](PHASE_6_3_WESTY_DIAGNOSTICS.md).
- **Phase 6.4 — real-time ConPTY terminal over milepost.v1.** Agent `TerminalManager.cs` hosts
  ConPTY `powershell.exe` sessions (2-session cap, 15-minute idle, 2-hour max age, socket-loss
  teardown) in agent 1.24.0, which advertises the `terminal` capability; the RT backend adds the
  `/term` browser route and the `POST /svc-term-open` broker
  (`realtime/backend/src/terminal.js`); the portal adds `terminal.php` (vendored xterm.js 5.5.0)
  and `terminal_open.php`. The open grant is rooted in the agent's own token digest
  (`agents.auth_token_hash`), so the agent verifies the HMAC before any ConPTY work; the ticket is
  rooted in `service_secret`. Spec:
  [`PHASE_6_4_REALTIME_TERMINAL.md`](PHASE_6_4_REALTIME_TERMINAL.md).

**Three founder-gated tails are honestly NOT done:**

1. **The 6.3 migration is not registered in the protected catalog and was not applied**
   (`migration=none`). `tools/deploy/migration_lib.sh`, the `deploy-production.yml` choice list,
   and `tests/repo/deploy_migration.test.js` pin the fixed 25-id selection; adding one is a
   founder-approved catalog registration plus a protected `migrate` run. Until then the
   diagnostics surface fails closed — no session storage and no `westy_permission` column.
2. **The production RT backend container still runs pre-terminal code** (milepost-rt on Linode
   173.255.206.232, `/opt/milepost/realtime`, `docker-compose.app-relay.yml`), so the `/term`
   browser route does not exist in production yet. The documented manual redeploy in
   [`deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md`](deployment/MILEPOST_RT_DEPLOYMENT_RECORD.md)
   applies — the box has no git checkout, so the entire `realtime/backend/src/*.js` set is copied
   from current `main` (`cp -a` backup first), then
   `docker compose -f docker-compose.app-relay.yml up -d --build milepost-rt`, then the M15
   proxy-network check. No SSH credential for that host exists on the build machine; this is a
   founder step.
3. **Agents 1.23.0/1.24.0 are not built, signed, or rolled out** (signing machine). Until a device
   runs 1.24.0+ and advertises `terminal`, the portal terminal page gates it off honestly
   ("needs agent 1.24.0").

### Customer Service Tools ownership boundary (updated 2026-09-05)

Milepost supplies **tenant, asset, and telemetry context only**. Safeharbor owns help-desk operations,
service workflows, versioned service-goal/SLA behavior, technician time and its approval trail, customer
portal views, and scheduled archived delivery-tracked business reports. 8 West ID owns OIDC identity,
tenant claims, roles, and preferences. Coastmark owns financial posting and approved billing workflows.
Separately approved Safeharbor time may become Coastmark **draft invoice lines**. Milepost's dedicated
[billing snapshot](contracts/COASTMARK_BILLING_SNAPSHOT_V1.md) now supplies current managed-device counts
under its own signed tenant/customer contract; Coastmark owns the frozen evidence and rates. Neither
source approves, posts, sends, pays or mutates a ledger automatically. Customer endpoint control is
excluded from Customer Service Tools.

Milepost's existing per-client executive report remains an **internal, read-only telemetry-context surface**
for 8 West staff. It is not a customer portal, report-delivery engine, billing surface, or endpoint-control
path. The [managed customer directory producer](MANAGED_CUSTOMER_DIRECTORY.md) is a narrow production channel
for stable customer identity/context only. It is live at `bc0110614605f4f615b44d4061147100f0eccf32` for the
exact `8west` tenant, with one recurring worker after an ordered 8 West IT v1/v2/v3 canary. It does not create
identity grants, financial records, tickets, or endpoint actions. Safeharbor's own roadmap and release evidence
are authoritative for the customer-service capabilities; the repository-scoped Phase 8 scores preserved below
are dated historical measurements, not a current cross-repository recalculation.

### Managed-customer identity v2 producer + delivery worker (LIVE; worker returned OFF after canary)

Milepost has a permanent 8 West ID customer binding table, a destination-specific
v2 outbox, a transactional producer, and an admin-only two-step customer
onboarding page. The release is merged, migrated, and installed.
The first binding can be created only in the exact provider tenant `8west`; client, Safeharbor v1 event, ID
binding, and ID v2 event commit together. Bound rename/delete actions advance both histories contiguously or
roll back. Browser creation now always uses that identity-bound path; Add Computers accepts only an existing
customer and cannot create an unbound name-only row. The
producer blocks the 8 West IT master customer UUID, freezes the permanent identity slug, keeps weekly report
and owner-invite emails separate, and fixes the only customer role to `client_owner`.

The controlled Lifestyle path completed without creating a duplicate customer.
It crossed Milepost to 8 West ID and Safeharbor, then returned the temporary
sender and allowlists to off/empty. It did not create a billing transaction or
grant endpoint control. The worker still refuses to use the portal-wide
database principal and keeps its narrow database boundary. See
[`MANAGED_CUSTOMER_IDENTITY_CONTRACT_V2.md`](MANAGED_CUSTOMER_IDENTITY_CONTRACT_V2.md) and the
[`protected foundation runbook`](deployment/MANAGED_CUSTOMER_IDENTITY_OUTBOX_DB_FOUNDATION_2026_08_29.md).

### Westy provider-failure reporting production foundation (2026-08-27; deployed dark)

PR #412 merged as `c1473d41a9eb2da38959b140bbadaaaf5f7aa776`, and exact-main CI
`33090532088` passed. Protected production audit `33091475788`, migration apply `33091627244`, idempotent
replay `33091739659`, post-migration audit `33091880231`, deploy `33092072837`, and final audit
`33092166851` all passed. Production now accepts exact SHA
`c1473d41a9eb2da38959b140bbadaaaf5f7aa776`.

The first migration reached exact empty S2 after a verified logical backup and bounded pre-DDL recovery
intent, then wrote its matching receipt. The replay reported `MIGRATION ALREADY APPLIED`, created no new
backup, intent, or DDL, and preserved zero health and zero failure rows. The deploy replayed that same exact
state before installing the portal source. Safeharbor has one active `8west` / `milepost-westy` identity
whose `last_seen_at` remains null. Both apps have the same dedicated secret only in protected server
configuration, without exposing its value. The sender is false, both allowlists are empty, no recurring
worker exists, and a manual disabled-worker check made no network request. The production foundation is
therefore installed but unable to deliver anything.

The slice reports only a failed provider call or an empty provider reply. It freezes one fixed-message,
tenant-owned `event=failure`, `app=milepost`, `surface=westy_chat` payload in the dedicated
`westy_failure_outbox`; it does not reuse `svc_outbox` or `managed_customer_outbox`. A successful or
recovered call updates only Milepost's local `westy_provider_health` row and has no wire representation, so
AI cannot close or resolve a Safeharbor ticket. Safeharbor remains the ticket/workflow owner and a human must
finish unresolved work. Provider-authored error text remains in Milepost's bounded local audit only and
never becomes an outbox or dispatcher argument. The payload carries no customer question, history, reply, email, endpoint,
credential, response body, financial instruction, or autonomous action.

The Safeharbor receiver and human-provisioned identity, protected Milepost migration, and dark portal deploy
are complete. The first canary now waits for a **genuine** provider-call failure or empty reply under exact
tenant `8west`; do not fake an outage or break a credential to force one. Only after that manual canary proves
a strict receipt and a matching **open** Safeharbor ticket may the sender admit exact allowlists and the
recurring CLI worker be scheduled. A later Westy success remains local: it emits no recovery or close event,
and the ticket stays open until a human finishes the work. Rollback switches transport off, unschedules the
worker, and leaves the additive schema dark; it does not improvise destructive DDL or delete incident evidence. See
[`WESTY_FAILURE_REPORTING.md`](WESTY_FAILURE_REPORTING.md) for the exact fixed-message wire contract, activation,
canary, and rollback gates.

This release rejects every active tenant allowlist except exact `['8west']`. Multi-tenant expansion is blocked:
tenant identity is intentionally absent from the privacy-bounded body, so the receiver's current same-second
replay identity could collide across tenants, and Milepost's 128-character model boundary exceeds the
receiver's current 64-character boundary. A future separately reviewed slice must add a privacy-safe opaque
event discriminator, align those lengths, and prove cross-tenant replay before this allowlist may widen.

Stable Logbook tenant-contract checkpoint 2026-08-27 — **PR #406 is merged and deployed at
`f19b07a0868a9d4bd62f8a386c9e2bca91c067a1`.** The export now keeps Milepost's protected local SQL
`tenant_id` separate from the stable 8 West ID `suite_tenant_id` used by Logbook; callers cannot supply
either tenant identifier. Exact-main CI `33053651714`, pre-deploy audit `33054131219`, protected deploy
`33054187476`, and final zero-delta audit `33054261996` passed. The protected `config.php` hash stayed
`8572fd9fed2ca3bf2c1ed9ab96c8f2db5f0808352da010f0909788dba63a7dd3` and was untouched. Because the
new stable suite-tenant field is not configured yet, the export remains closed and no Logbook delivery or
customer import was activated. Public `/login.php` returns HTTP 200 and the signed-out root still redirects
to login.

Managed-customer production checkpoint 2026-08-27 — **PR #404 merged and the database foundation plus
portal deployed DEFAULT OFF at `8ac4f65afbc4a0bfbd38b252484d3a25b908a7a8`.** PR CI `33049240341`,
exact-main CI `33049707578`, pre-migration audit `33050236090`, first apply `33050313380`, idempotent
second apply `33050380643`, pre-deploy audit `33050456636`, protected deploy `33050533427`, and final
zero-delta audit `33050608591` all passed. The first apply preserved seven legacy clients and produced exact
empty S2 with zero adopted clients and zero outbox events; the second apply reported `MIGRATION ALREADY
APPLIED` without another backup or DDL. Public `/login.php` returns HTTP 200 and the signed-out root returns
the expected login redirect. This checkpoint does not prove a customer canary or delivery; those remain
separately controlled.

Tenant-wide managed-customer activation checkpoint 2026-08-27 — **PR #410 merged and production is exact at
`bc0110614605f4f615b44d4061147100f0eccf32`.** Exact-main CI `33072645994`, protected pre-deploy audit
`33073334073`, deploy `33073409560`, and zero-delta post-audit `33073483221` passed. A full protected backup
was scratch-restored before activation. The existing 8 West IT customer was frozen as v2 with a temporary
canary name and immediately as v3 with its real name restored. Tenant-wide delivery then sent v2 and v3 in
order with HTTP 200, zero attempts, and no dead letter; a third tick had zero due work. Safeharbor finishes at
version 3 with three immutable receipts while its 277 tickets and 541 messages remain unchanged. The exact
`8west` transport and one root-owned minute worker are live; the first scheduled tick was clean. Logbook is a
separate activation.

Smarter Alerts v1 production checkpoint 2026-08-22 — **PR #396 merged and its portal plus exact additive
`alert_workflows` schema deployed at `52315793178f487f01314b3f6fe276642acec170`.** Main CI `32610354231`,
protected audit `32610595157`, deploy `32610633946`, and zero-delta post-audit `32610701951` passed. The
bounded slice adds default-on Windows System/Application Event Log error sensing, explicit-policy process
watches, default alert rules, and tenant-safe technician assignment plus timed notification muting across
endpoint, network availability, and interface alerts. Muting never hides or resolves an incident. Windows
agent/package 1.22.0 is not signed or rolled out; named-device sensor acceptance remains open. See
[`SMARTER_ALERTS_V1.md`](SMARTER_ALERTS_V1.md).

Production checkpoint 2026-08-23 — **the migration-free custom-metrics
follow-up merged in PR #397 and was deployed inside the then-current `e99f4ea`
release.** Successful attributed scheduled
scripts can emit up to sixteen finite, bounded `custom_*` numbers into the existing tenant-scoped metric and
alert engine. Failed/unattributed jobs are inert; the rule editor exposes only keys observed under the bound
tenant; there is no new agent, table, provider, SMS/push channel, instance label, or parallel alert engine.
See [`SMARTER_ALERTS_CUSTOM_METRICS.md`](SMARTER_ALERTS_CUSTOM_METRICS.md).
The release also carries PR #398's strict RS256/JWKS verifier. Exact-main CI run `32623133065`, protected deploy run
`32623472376`, and receiver backup
`/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260823T063928Z-e99f4ea51b735f662af3f6ec719871bd4ad16d53.wZv2ki`
passed. A fresh signed-in 8 West ID session entered Milepost after the issuer
switched to RS256 at `2026-08-23T07:04:43Z`. After more than 21 hours of clean
observation, production contracted to `RS256` only at
`2026-08-24T04:17:47Z` and removed Milepost's identity-only suite secret. A
generated legacy HS256 token was refused with `unexpected_algorithm`, the
ordinary login route remained HTTP 200, the deployed application SHA stayed
`e99f4ea`, and a fresh post-contraction ID session entered the dashboard
without another login. No alert code or data changed. The transient first-attempt file
mode regression, repair, backup, and rollback evidence are recorded in
[`deployment/RS256_ONLY_CONFIG_CONTRACTION_2026_08_24.md`](deployment/RS256_ONLY_CONFIG_CONTRACTION_2026_08_24.md).

Previous revision 2026-08-21 — The Self-Healing v2 and tenant script-sharing source chain was merged through
`2470415280e8eda2638d62c5a9ad17ca2d7fe36a`; its four database foundations were applied in order through
database-only protected runs `32554087421`, `32554130808`, `32554169787`, and `32554210713`. At that checkpoint
the portal remained on the historical live-only hotfix baseline `641dd6b04da9f1f2d143ea844b1c0cdb9512d439`
and application deployment was still pending.

Previous revision 2026-08-16 — **The default-off SNMP health, availability-alert, current-interface, LLDP, and
per-interface history capability release deployed at `c6716ea5c4b8907b105325adb30681dfcaa0a7f1`; its accepted
production-closeout record is deployed at `04f5633af560602e91e826cbf2cf29fb13a2e301`.** All five protected
migrations were applied through verified release controls. Agent 1.21.0 is signed, immutable-published with
`fleet_wide=false`, and installed only on RPM-DC1. The exact-interface network-rules release is also deployed
and accepted default-off; its bounded canary proved fresh-evidence open, streak, signed-in NOC acknowledgement,
and two automatic recoveries with notifications off before returning every policy and gate off. The bounded two-device history canary appended 72 exact
interface samples across four completed reports and proved honest baseline-to-current traffic plus
error/discard rates on all 18 interfaces per AP. Discovery, LLDP, and availability alerts remained quiet,
and the canary returned every SNMP gate, profile, collector, lease, marker, and timer to off/quiet state.
The earlier real alert CRITICAL and RESOLVED messages are now provider-traced as delivered, closing the
remaining mail evidence gap. This is one named-client scope, never fleet-wide authorization.
**At that checkpoint the accepted production SHA was
`17b8fadf7eb1f468b7e9760aa32a488c36686b3e`; the next deployment used that SHA as its
expected-current baseline.** The `04f5633…` SNMP closeout release above is
historical; the later live-only Windows installer/RustDesk hotfix line and the database-only feature
foundation are reconciled in the new production record. Interface-history evidence:
[`deployment/SNMP_INTERFACE_HISTORY_CLOSEOUT_2026_08_16.md`](deployment/SNMP_INTERFACE_HISTORY_CLOSEOUT_2026_08_16.md).
Full LLDP release and canary evidence:
[`deployment/SNMP_LLDP_CLOSEOUT_2026_08_16.md`](deployment/SNMP_LLDP_CLOSEOUT_2026_08_16.md). Alert evidence:
[`deployment/SNMP_ALERT_CANARY_2026_08_16.md`](deployment/SNMP_ALERT_CANARY_2026_08_16.md).

The LLDP boundary remains default-off: a separate exact-device `lldp_poll` operation, bounded IEEE
LLDP-MIB collection, latest-neighbor presentation, conservative same-client topology resolution, and no
assumption that an LLDP local port number is IF-MIB `ifIndex`. It persists no guessed edge and changes no
health or availability state. There is no activation UI, endpoint job, automation, service ticket, SNMP
SET or trap listener. Agent 1.21.0 adds fixed per-interface error/discard counters, immutable samples,
bounded hour/day rollups, and lazy per-interface charts. Richer network thresholds/inventory, traps, and
broader-vendor acceptance remain outside the released boundary.

Previous revision 2026-08-16 — `c6716ea5c4b8907b105325adb30681dfcaa0a7f1` deployed the protected
interface-history migration and agent 1.21.0 capability release. Its bounded canary and production rollup
were then closed and recorded by the current accepted production release.

Previous revision 2026-08-16 — `75861577fd0713cf229b166b07140ec06fbee67a` deployed the protected
default-off LLDP migration and portal release before per-interface reliability history was added. Agent
1.20.0 was signed and published only for RPM-DC1; its bounded two-device LLDP canary persisted safe
`unsupported` evidence with zero guessed neighbors and returned all gates off. That accepted production
SHA is historical after the interface-history and agent 1.21.0 release.

Previous revision 2026-08-15 — `94669af321fe3bf5f8345034dd7aa280078640fc` deployed the protected
default-off health, availability-alert, and current-interface release before LLDP was added. Agent 1.19.0
was signed and published only for RPM-DC1; the bounded health/interface evidence passed, with interface
collection returned off. That accepted production SHA is historical after the 2026-08-16 LLDP release.

Previous revision 2026-08-13 — **The default-off Phase 7.3 SNMP foundation and the bounded 1.17.1 diagnostic
canary are deployed; the UDM Pro attempt is classified safely as `timeout`, while every SNMP runtime feature
is off.** The foundation first deployed at `6b239f440a9f81ad795c23b0cdec1a017e8e40bd`.
PRs #323 and #326 added the protected six-table schema, tenant-safe collector lease contract,
bounded polling implementation, and agent 1.17.0 source. Protected audit `31674531262` and
migration/deploy `31674682480` succeeded with a verified 41,619,297-byte logical backup. PR #330 added the
closed four-category diagnostic contract and deployed at `1e29f460…` through audit `31736157163`, deploy
`31736218924`, and post-audit `31736306375`. Signing run `31736381658` produced verified 1.17.1
EXE/lite/full artifacts from that exact commit; the immutable delivery hashes and fresh leaf thumbprint were
re-pinned with `fleet_wide=false`. Only RPM-DC1 (agent 10) received a 1.17.1 target. It upgraded,
reconnected, cleared the target, and retained `snmp_collector`. The protected RPM credential/profile/
collector were enabled only long enough for one `192.168.0.1/32` cycle: run 2 attempted one host and stored
only `failed/timeout`, with zero reachable, zero identified, no truncation, no devices, and no raw error or
packet fields. Discovery was then disabled first; the three rows were disabled, the seven-day cadence was
restored, and a later heartbeat proved no third run. Polling and v2c never enabled. **RPM-DC1 RustDesk recovery
remains accepted.** PR #324 permanently persists
private-relay settings across ordinary agent restarts and repeats
the relay directive through heartbeat. The signed build and one-device canary passed an actual
EightWestAgent service restart, and Frankie then completed the real RustDesk viewer acceptance. The
closeout record is [`deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md`](deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md).
**Phase 7 multi-tenancy and automatic provisioning are live: the bounded foundation and
atomic lifecycle/reclaim are deployed, and production runs in `tenancy.mode = 'pool'`. T-0 through T-7, endgame Slices A-C,
two remediation rounds, and the final T-SR GO remain the engineering base. The tenant-loop
containment first released at `2d6a5f7`; lifecycle/reclaim first released at
`55d6575987c6e36871aa7e82bc0709cee709331f` (push CI `31460510241`, protected deploy
`31460685148`, successful post-deploy audit `31460737023`). PR #320 connected Milepost to the
suite-wide shared Westy v1 layout (push CI `31585538096`, protected audit `31585753803`, protected
deploy `31585818642`, `migration=none`). Westy now supports shared drag, resize, persistence, and
mobile-sheet behavior while Milepost retains its local chat engine, permissions, data, and onboarding
logic. Suspend/close now atomically
preserve origin, disable enrollment, cancel pending work, skip pending alert deliveries, dead-letter
undelivered service-outbox rows with a fixed bounded reason, reclaim endpoints to the exact reserved
house client `8 West Reclaimed Devices`, update status, and audit. Reactivation changes status only;
device/key restoration is manual and stale outbound messages remain retired. The Authenticode wider-rollout
gate remains OPEN client-by-client only, with each named client requiring Frankie's explicit
approval. The service-authenticated automatic provisioning receiver, protected receipt migration,
dedicated-secret configuration, first external pilot, and receipt-bound Westy onboarding are live.
The former browser/config one-slug admission doorway is retired. Because non-house ownership exists,
rollback to `single` is forbidden. The activation/provisioning contract is
[`PHASE_7_POOL_ACTIVATION_READINESS.md`](PHASE_7_POOL_ACTIVATION_READINESS.md); the shared browser-layout
boundary is [`SHARED_WESTY_LAYOUT.md`](SHARED_WESTY_LAYOUT.md).** Previous revision
2026-08-06 — **BOTH remaining Phase 6 slices shipped: (a) vulnerability + USB visibility and (b)
6.3b compliance evidence packs, both DEFAULT OFF; agent 1.15.0 released and F6 PROVEN on battery
on live hardware; production at `530bfa55…`. Two defects in existing code were found and fixed along
the way (dead client-report range links; an orphan test suite CI never ran), and one repo-guard
premise was found stale and left for a founder decision. Previously the same night: Phase 6 slice
(a) (vulnerability + USB visibility, SENSING ONLY) shipped and deployed; agent 1.15.0 merged but NOT
yet signed or rolled out; F6 fixed and agent 1.14.0 fleet-rolled earlier the same night. Production
at `68882d83…` after a same-night production incident (a `cfg()`-arity fatal on the device page)
that was detected and fixed within minutes — recorded in full below, including the standing lesson
that `DEPLOY OK` is not a health check.** Previous revision
2026-08-05 — **Phase 6 security slices land: 6.1c governed host isolation COMPLETE
end-to-end (founder-witnessed drills ALL PASS), 6.1a AV-posture sensor shipped, the Westy slices
(6.0a–6.2c) live; the 8 West ID suite-SSO portal side merged and then DEPLOYED late 2026-08-02
(founder-dispatched, evidence in the SSO bullet below — MC's side stays gated); 6.1b
ransomware-canary APPROVED and building — b1 (portal chain) and b2 (agent 1.12.0) SHIPPED, with
1.12.0 installed + pinned in production 2026-08-03 and the canary dogfood rollout DONE
2026-08-03 (both devices verified on 1.12.0, evidence below); the repaired enrollment delivery
path verified by dry run 2026-08-05 (full install test deferred, §9 note); **the b3 acceptance
drills RAN 2026-08-05 — the alert chain passes end to end on both signals, but three defects were
found (two SEVERE) and wider 6.1b enablement is BLOCKED pending a b4 fix slice.** Production
advanced to `604f56a…` in the process. v1.0 stays DECLARED (2026-07-20, below) — everything since
is post-1.0 (v1.x) development.** Since the previous entry (2026-07-27):

- **RPM-DC1 RustDesk relay lifecycle repair CLOSED 2026-08-12.** The endpoint was online but its
  authoritative LocalService RustDesk profile had fallen back to the public rendezvous context,
  producing "ID Doesn't Exist" from the private-relay viewer. A narrow re-enrollment restored the
  private relay. PR #324 shipped agent 1.16.1, signed and pinned it, deployed the heartbeat repair,
  and passed a real agent-service restart on RPM-DC1. Frankie then confirmed the viewer connection
  works. Fleet-wide rollout remains off. Full evidence and rollback boundaries:
  [`deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md`](deployment/RPM_DC1_RUSTDESK_CLOSEOUT_2026_08_12.md).

- **6.1b b4 fix slices SHIPPED + DEPLOYED 2026-08-05** (founder-authorized; scope + rulings in
  [`PHASE_6_1B_B4_FIX_SLICE.md`](PHASE_6_1B_B4_FIX_SLICE.md)): **PR #229** — F3's server-side fix
  (canary alerts are human-resolve-only via a code-keyed, policy-unreachable predicate; duplicate
  suppression; the alert engine's first regression net, 24 hermetic checks) and **PR #230** — agent
  **1.13.0** (F1: `KnownFolders.cs` per-user KFM resolution per ruling B4-R1(a), with the matching
  closed-world guard; F4: 64 KB watcher buffer + counted overflow reported as `rw_watch_overflow`
  instead of an undercounted velocity; F2: `rw_canary_count` coverage + latch-safe top-up + honest
  blanks) plus its portal surface. Both merged with green CI; production advanced to `862a0e77…`
  (audit `31030608269` `AUDIT OK`, deploy `31030801182` `DEPLOY OK`). The velocity floor was **not**
  raised (probe measured 0 events/min idle on the real KFM roots — the B4-R2 evidence bar for a
  raise is unmet).
- **Agent 1.13.0 signed, released and dogfood-rolled 2026-08-05 — and the rollout immediately
  found three more defects** (full record: [`PHASE_6_1B_B4_FIX_SLICE.md`](PHASE_6_1B_B4_FIX_SLICE.md) §1/§4).
  Signing run `31034752277` at `9076ffb8…` → `SIGN RELEASE OK` (leaf `0AAF4FE5…72B1`); templates
  placed with `.bak-1.12.0` rollbacks and hash-verified on disk; `config.php` re-pinned
  (`target_version 1.13.0`, both `expected_sha256`, and **the thumbprint re-pinned per the Phase 1D
  §9 standing rule**); `fleet_wide` still `false`, `mode` still `immutable`. Both dogfood devices
  reached **1.13.0**.
  **F5 (SEVERE — a defect IN the b4 F1 fix):** `KnownFolders` allow-listed `S-1-5-21` profile SIDs
  and therefore skipped **Entra ID (`S-1-12-1…`) accounts** — the M365 default, i.e. exactly the
  KFM machines F1 protects. The operator's own profile was skipped; coverage measured
  `rw_canary_count C: = 3, D: = 0`. **The b4 F2 coverage gauge is what surfaced it** — before b4 the
  volume would have reported a healthy `rw_canary_tripped = 0` while guarding nothing.
  **Fixed in PR #232 (agent 1.13.1, CI green): exclusion-based profile selection, two pure seams,
  and a guard pin so the allow-list can never return; harness 413 → 422. NOT yet signed or rolled
  out.**
  **F6 (SEVERE — recorded, not fixed):** agent self-update **never completes while a laptop is on
  battery** — the one-shot scheduled task inherits Windows' "AC power only" condition and sits
  `Queued` indefinitely while nothing surfaces the stall (the portal shows "update pending"
  forever). This is the 6.1c **i5** finding with a specific, very common trigger; it needs its own
  slice and affects fleet updates generally, not just 6.1b. Device id 4 was completed manually via
  `msiexec`. **F7 (LOW):** staged update MSIs are never cleaned up (15 files ≈ 350 MB).
- **Agent 1.13.1 shipped and rolled out the same evening — the F5 fix is PROVEN on live hardware,
  and it exposed F9.** Signing run `31044916089` at `f5dfc138…` → `SIGN RELEASE OK`; templates
  placed with `.bak-1.13.0` rollbacks, on-disk hashes verified equal to the config pins; both
  dogfood devices reached **1.13.1**. Device 2's `D:` coverage moved **0 → 2**: the Entra ID
  profile now resolves and canaries sit in the operator's real OneDrive Desktop.
  **F9 (SEVERE, a SECOND defect in the b4 planting path):** plant targets were index-bound
  (`roots[i % roots.Count]`), so slots assigned to an unwritable root retried that same root
  forever instead of falling back. Measured cause: the operator's OneDrive KFM `Documents` folder
  on `D:` exists, is not a reparse point, and grants SYSTEM FullControl, yet **refuses every file
  create** (a two-account KFM conflict — the profile carries both `Documents` and
  `Documents - GG IT Security`). Real coverage was pinned at **2 of 5**. **Fixed in PR #234
  (agent 1.13.2, CI green): `PlantRootOrder` fallback, one `TryPlantOne`, shortfall stated in the
  local log, and a guard pin so index-bound placement cannot return; harness 422 → 429.**
  **Pattern worth keeping: F5 and F9 were BOTH caught by the b4 F2 coverage gauge** — the honesty
  telemetry paid for itself twice in one evening.
- **Agent 1.13.2 shipped, rolled out and VERIFIED the same evening — the b4 slice is functionally
  COMPLETE on live hardware.** Signing run `31051282802` at `f8ce20cb…` → `SIGN RELEASE OK` (MSI
  `ProductVersion 1.13.2.0`, signature Valid, leaf `0AAF4FE5…72B1` unchanged, so no thumbprint
  re-pin was due this round); templates placed with `.bak-1.13.1` rollbacks and hash-verified equal
  to the config pins; both dogfood devices on **1.13.2**. **Measured result: `rw_canary_count` = 5
  on BOTH `C:` and `D:`, held across consecutive passes, with no shortfall warning in the agent
  log** — the three canaries that had starved against the unwritable `Documents` root now sit in
  the operator's real OneDrive Desktop, which is the F9 fallback behaving exactly as designed.
  Carried forward, unfixed and recorded: **F6** (self-update stalls on battery — affects ALL fleet
  updates, recommended as the next slice), **F7** (staged MSIs accumulate), and the machine-local
  OneDrive two-account known-folder conflict that makes that `Documents` folder unwritable (an
  environment issue, not a Milepost defect).
- **PHASE 6 IS COMPLETE — founder-ratified 2026-08-06 (Frankie: "Phase 6 signature is good by me").**
  The finish line was written the same day
  ([`PHASE_6_COMPLETION_BOUNDARY.md`](PHASE_6_COMPLETION_BOUNDARY.md)), the one outstanding criterion
  was closed in a single founder sitting that evening, and §6 is signed. **What closed it:** `vuln`
  turned ON and `compliance` turned ON (both verified by reading the running config — the first edit
  silently omitted `compliance`, which a passing `php -l` cannot detect); the 6.2b USB sensor enabled
  on both dogfood devices via policy 10 **and drilled live** (0 with nothing attached → 1 with a
  stick inserted, sustained, with the ransomware canary verified unaffected by the same edit); and
  6.1a confirmed assigned to both devices. The fourth item resolved itself into a finding: **wider
  6.1b enablement was moot — no other endpoint is eligible**, because every customer machine sits
  below the 1.12.0 sensor minimum. **Completion is against the §2 boundary only.** The §4f gaps stay
  open and accepted, not closed: `rw_watch_overflow` has never produced a sample, the quiet-week
  criterion has never run, Safe Harbor ticket creation is still unverified from Milepost, 6.1a has no
  dedicated drill, F7 is unfixed, there is no power-state signal, two customer machines remain
  offline, and Macs have no Phase 6 posture coverage at all. Phase 6 finished its scope; it did not
  finish the product. **Superseded status (kept for the record):** when written, the boundary read
  BUILT but NOT COMPLETE —
  [`PHASE_6_COMPLETION_BOUNDARY.md`](PHASE_6_COMPLETION_BOUNDARY.md) (2026-08-06, founder-requested,
  **pending founder ratification**) defines six acceptance criteria and measures the live system
  against them. Five are met: every scoped slice is built, reviewed, merged and deployed; every
  in-service slice has been drilled on live hardware; the honest-blank doctrine holds and has caught
  real defects; the permanent boundaries are intact and measured; and the open gaps are named.
  **One is not met (C2): four switches nobody has been asked to rule on** — `vuln` is OFF,
  `compliance` is OFF, the 6.2b USB sensor is deployed but no policy enables it (0 samples), and the
  security sensors run narrowly (6.1a on 1 device, 6.1b on 2 of the 3 devices reporting at all).
  None of those is a defect; each is a decision that has not been made. **The criterion exists so
  that "nobody asked" cannot be mistaken for "done", and so a phase that is 100% built and partly
  dark is never described as finished.** No further code is needed to complete Phase 6 — only a
  sitting in which the founder rules on those four items. **Until §6 of that document is signed,
  Phase 6 must be described as built, partially in service, and not complete.**
- **Phase 6 slice (b) — 6.3b COMPLIANCE EVIDENCE PACKS — BUILT, VERIFIED, MERGED AND DEPLOYED
  2026-08-06, DEFAULT OFF.** Design #244, build #246. An **internal, admin-only, read-only**
  per-client evidence pack mapping Milepost telemetry to HIPAA / SOC 2 / PCI / CMMC control areas.
  Milepost is an internal operator-facing telemetry product; customer-facing service reporting belongs
  to Safeharbor. This is a work list for 8 West staff, not a customer handout — that boundary settled
  the audience question rather than a preference.
  **The finding that shaped it: Milepost can evidence very little of what these frameworks ask.**
  Measured against real client data on the deployed code: of **30 control areas, 8 are evidenced,
  6 unavailable, and 16 are "not evidenced by Milepost"** — no disk-encryption signal exists at all
  (no BitLocker/FileVault field anywhere), nor MFA, backups, host firewall, local admins, password
  policy, Secure Boot, log retention, read/view auditing, or anything whatsoever on Mac endpoints.
  Every one of those 16 renders **explicitly, with a reason**; none is silently dropped. The gap list
  splits usefully into *fixable* (encryption, firewall, admins, password policy — Windows already
  knows these; each is a small sensor) and *never-fixable by software* (training, written policies,
  physical controls), which makes it a build list as much as a report.
  **Honesty enforced structurally, not promised:** a fail-closed per-framework gate (HIPAA and SOC 2
  sourced; **PCI and CMMC ship unsourced, so no mapping is shown for them** until their control
  identifiers are checked against the published standards — the curated-catalog pattern from 6.2a);
  a repo guard that scans the rendered surface for verdict words (*certified, compliant, passed,
  failed, score, grade, rating,* any percentage) against an explicit allowlist of negated sentences,
  **proven non-vacuous** by injecting "compliant" into a rendered title and watching it fail; and an
  XOR invariant that every area carries either evidence signals or a reason, never both, never
  neither. No new tables, no migration, no new metric keys, no new alert rules.
  **Adversarial verification before merge found five real defects — 29 concerns raised, 18 refuted,
  11 surviving, collapsing to five distinct issues.** Two were blocking and are FIXED:
  **(1) the page and the CSV export contradicted each other** — the export built its own signal bag
  and omitted three signals the page collects, so the same client at the same moment read "Evidence
  present" on screen and "Signal unavailable" in the downloaded file, and the CSV is the copy that
  gets filed. Root-caused, not patched: **one shared `compliance_gather_signals()`** that both
  surfaces must call, with a guard (proven non-vacuous) forbidding either from building its own.
  **(2) `os_security_updates` was structurally dead** — fed from `patch_fleet()`, which does not
  select `pending_json`, so the finder returned nothing every time and two control areas
  under-reported forever. Confirmed against **live production data**: the old shape yields 0 findings
  for every real agent; the fixed path yields the correct finding on a real multi-valued
  classification while still excluding definition-update churn. It now scans every agent, not just
  the first. Also fixed: a missing `t.instance = s.instance` join predicate in the export, the
  no-silent-drop guards the design specified but that were never written, and **the feature having no
  door at all** (nothing linked to it; a switch-gated NOC link now exists, guard-pinned).
  **Verified by EXECUTION against production after deploy**, per the standing lesson below — the
  shared gatherer was run against real client data and returned 9 real signals with all 30 areas
  resolving. `compliance.enabled` is **OFF**; flipping it on is a separate release decision.
- **Two defects in EXISTING code found while building slice (b), both fixed.**
  **(a) `client_report.php`'s 7/30/90 range links were dead in production** (#247). The page rendered
  them but parsed its id with `client_dashboard_requested_id()`, which enforces the *dashboard* route
  contract of exactly ONE query parameter — so every range link returned null and rendered the
  neutral "report is unavailable" panel. Only the default 30-day view ever worked, and the page's own
  range whitelist was unreachable dead code. **The existing guard passed because it only checked the
  parse call was PRESENT, never that a rendered link resolved.** Fixed without dropping the
  hardening: `mp_client_report_request()` keeps the anti-smuggling posture (the raw query must equal
  a canonical shape, so encoded/duplicated/reordered/extra fields are still refused) while permitting
  the one documented parameter, and an off-whitelist range is refused rather than silently defaulted.
  One source of truth (`MP_CLIENT_REPORT_RANGES`) now feeds both the links and the parser so they
  cannot drift; 12 route cases added.
  **(b) `portal/tests/vuln_test.php` was an ORPHAN** (#243) — the 6.2 suite shipped in neither
  `ci.yml` nor any repo guard's `execFileSync`, so its 42 checks (the fail-closed catalog, the
  classification fix, the `cfg()`-arity gate) **never executed in CI**. Wired in, with a guard pinning
  that CI invokes it. A suite nothing runs protects nothing, and the gap is invisible from outside.
- **Open finding for the founder — a repo guard's premise has gone stale.**
  `tests/repo/phase4_readiness_audit.test.js` declares four client-dashboard files "PR #9 exclusive"
  and fails if they appear in any change set, on the stated premise that they *"exist ONLY on PR #9's
  branch."* **All four are on `main`** — PR #9 was merged long ago — so the guard now permanently
  forbids editing live production code, which is the exact failure mode its own comment describes
  about the version it replaced. It was NOT touched: slice (b)'s route helper was placed in the
  report's own lib instead, which honours the guard's intent. **Retiring or re-scoping it is a
  founder decision, deliberately left open rather than resolved unilaterally at 2am.**
- **F6 IS PROVEN ON LIVE HARDWARE — agent 1.15.0 installed itself while the laptop was ON BATTERY
  (2026-08-06, founder-witnessed).** This is the drill the 1.14.0 release could not perform: 1.14.0
  was *delivered by* 1.13.2's broken updater, so it carried the fix but could not demonstrate it.
  The 1.14.0 → 1.15.0 update is performed by **1.14.0's own updater — the fixed one** — and it was
  run deliberately on battery. **Measured: opt-in registered at 07:54:31Z, agent reporting 1.15.0 by
  07:55:23Z — under a minute, unplugged.** Before F6 this exact scenario left the one-shot scheduled
  task `Queued` indefinitely with nothing surfacing the stall. Post-update health on id 4: 15
  capabilities advertised (including the new `sensor_usb_storage`), `rw_canary_count C: = 5`,
  `agent_update_stalled = 0`, per-device `target_version` correctly consumed, no new alerts.
  **F6 is CLOSED.**
  **Honestly not verified:** Milepost collects **no battery/AC-power signal at all**, so the system
  cannot confirm its own precondition — "on battery" rests on the founder physically unplugging the
  machine, not on telemetry. Recorded as a backlog item: a power-state signal would let this drill
  (and any future battery-related behaviour) be self-evidencing.
- **Agent 1.15.0 SIGNED + PLACED + PINNED 2026-08-06.** `sign-release.yml` run `31081925382` at
  `82af8300…` → `SIGN RELEASE OK`. The artifact was downloaded and **independently re-verified before
  placement**: both MSIs `ProductVersion 1.15.0.0`, Authenticode **Valid**, signer
  `CN="8 West Ventures, LLC"`, and the measured SHA-256s equal to the workflow's own digests
  (full `21ee7d0c…5140`, lite `407b7a55…2b35`). Leaf thumbprint `0AAF4FE5…72B1` **unchanged from
  1.14.0, so no `allowed_thumbprints` re-pin was due this round** (checked against the live pin rather
  than assumed — this is the Phase 1D §9 stale-pin trap). Templates placed with `.bak-1.14.0`
  rollbacks whose bytes were verified to equal the outgoing config pins; `config.php` re-pinned to
  `target_version 1.15.0` + both `expected_sha256`, then **pins and on-disk bytes were re-read and
  confirmed equal before any rollout**. `fleet_wide` stays `false`, `mode` stays `immutable`.
- **Phase 6 slice (a) — vulnerability + USB visibility (SENSING ONLY) SHIPPED + DEPLOYED 2026-08-06;
  agent 1.15.0 signed and rolled to the dogfood laptop (id 4); the desktop (id 2) rollout is the only
  remaining step.** Founder-approved the same
  night; design + rulings in
  [`docs/superpowers/specs/2026-08-06-phase6-slice-a-vuln-usb-design.md`](superpowers/specs/2026-08-06-phase6-slice-a-vuln-usb-design.md).
  **PR #238** (portal): `lib/vuln.php` computes missing-security-update findings from the EXISTING
  `agent_patch_status` data plus a code-defined curated-app list, and a DEFAULT-OFF (`vuln.enabled`)
  "Security posture" section renders them. **Amendment A1 removed the originally-planned nightly MSRC
  fetch, its cron job and its migration** once recon showed Phase 3 already stores what the findings
  need — the slice therefore ships with **no network egress, no cron and no schema change**. Every
  finding carries the verbatim label *Evidence for review — not a scan result*, and the curated
  catalog ships **fail-closed**: every entry is `verified => false`, so a placeholder fixed-version can
  never produce a finding until a PR cites its source. **PR #239** (agent **1.15.0**): `UsbStorage.cs`
  — a read-only WMI `Win32_DiskDrive` sensor behind the `sensor_usb_storage` policy key (OFF by
  omission), metric `usb_storage_present` (count; a successful zero IS reported, an enumeration failure
  omits the sample), device model names sanitized and written to the **local agent log only, never onto
  the wire**. **No default alert rule** for the new metric — it is informational. Pins moved
  deliberately: harness 442 → **461**, agent capability set 14 → **15**, registry 15 → **16** rows /
  mins 5 → **6**, agent version 1.14.0 → **1.15.0** (csproj + `Product.wxs` together) and every guard
  that pins them. **PR #240** fixed a real defect found by an adversarial verification pass (below).
  **PR #241** is the incident hotfix (below). Production advanced
  `e86351fc… → 01ea3627… → 68882d83…`. **Nothing is enabled: `vuln.enabled` is OFF and no policy
  enables the sensor. Flipping either on is a separate release decision.**
- **The slice's quality record, honestly.** Three defects were found *after* the per-task reviews
  passed, each by a different mechanism, and all three are worth remembering:
  **(1) CI caught a broken invariant.** `westy_alert_rule_metric_keys()` must equal the bare keys of
  `alert_default_thresholds()` exactly; the plan wrongly told the implementer to add
  `usb_storage_present` to the vocabulary while shipping no default rule. Both the implementer and its
  reviewer independently concluded "no such guard exists" — the guard did exist, and only CI found it.
  Fixed by keeping the key OUT (b4's `rw_canary_count` precedent), with the rule now written into both
  the docblock and the test comment.
  **(2) A 34-agent adversarial verification pass caught a silent undercount.** It raised 27 concerns,
  refuted 26, and the survivor was real: `vuln.php` matched update classifications by **strict
  equality**, but the agent joins ALL of an update's WUA categories with commas — verified against the
  live Windows Update API, **10 of 12** pending updates were multi-valued
  (`"Security Updates,SQL Server Feature Pack"`). Most real security updates were therefore silently
  dropped — an undercount **in the reassuring direction**, which would have put two contradicting
  numbers on one device page (the Patch card counts correctly). Fixed in **PR #240** by comparing
  comma-split **tokens**, deliberately not a substring test (`"Definition Updates,Windows Security
  platform"` contains "Security" only inside a *product* name, and definition churn must stay
  excluded). Confirmed against real production data afterwards: device 2 stores
  `"Definition Updates,Microsoft Defender Antivirus"` and correctly yields no finding.
  **(3) PRODUCTION INCIDENT — the deployed code fataled on every device-page render, and only
  executing it found the problem. Measured user impact: NONE** — the Apache access log records **no
  `agent.php` request during the 12-minute window** and **zero HTTP 500s in the entire log**, and no
  PHP fatal was ever logged, because the window fell at ~00:12–00:24 Pacific with nobody using the
  portal. The defect was real and deterministic (reproduced on demand against the deployed bytes);
  it simply never reached a human. Recorded that way deliberately: neither inflated into an outage
  that did not happen, nor written off because it got lucky on timing.
  `vuln_render_device_section()` gated on `cfg()['vuln']['enabled'] ?? false`, but Milepost's
  `cfg()` is `cfg(string $key, $default = null)` — a flat lookup that REQUIRES a key. The
  zero-argument call threw `ArgumentCountError`, which `??` cannot rescue (the error is raised
  evaluating the call, before the coalesce runs), and the closure is invoked from the Software tab on
  every Windows device page because `workspace.enabled` is DEFAULT-ON. It passed `php -l`, the whole
  hermetic suite, all of CI, a task review, a whole-branch review AND the 34-agent verification pass —
  because **the test shimmed `function cfg(): array` with no parameters**, a shim laxer than the real
  function, so the broken call was never exercised against the real contract. Deployed at
  `01ea3627…`, detected within minutes by running the deployed code on the production PHP CLI, and
  fixed at `68882d83…` (**PR #241**) about twelve minutes later. The fix repairs all three layers: the
  call site, the shim's arity, and a new repo guard (proven non-vacuous) that forbids any zero-argument
  `cfg()` under `portal/` and any zero-parameter `cfg()` shim under `portal/tests/`.
  **Standing lesson, now doctrine: `DEPLOY OK` is a byte-delivery receipt, not a health check. A
  deploy is not verified until the changed code path has been EXECUTED against production.** This is
  the CLAIMS-vs-evidence rule the existing CLAUDE.md convention already states for new endpoints
  ("verify by hitting them, not just linting"); it now applies to every deploy.
- **F6 FIXED — agent 1.14.0 RELEASED, DEPLOYED AND FLEET-ROLLED 2026-08-06** (founder-authorized).
  PR #236 (merge `e86351fc…`) makes the self-update scheduled task run on battery (the `schtasks`
  AC-power condition is cleared) and adds the `agent_update_stalled` metric — the agent reports `1`
  after a 30-minute unconsumed-staging grace (portal default rule WARNING `gte 1`, auto-resolving),
  `0` once an update takes. Portal side deployed first: production advanced
  `862a0e77… → e86351fc…` (audit `31066599055` AUDIT OK, deploy `31067445517` DEPLOY OK, receiver
  backup `20260806T030550Z`). Signing run `31065620936` at `e86351fc…` → `SIGN RELEASE OK`
  (MSI `ProductVersion 1.14.0.0`, signature Valid, leaf `0AAF4FE5…72B1` unchanged — no thumbprint
  re-pin due); the artifact was downloaded and independently re-verified (bytes, signature,
  ProductVersion) before placement. Templates placed with `.bak-1.13.2` rollbacks, on-disk SHA-256
  verified equal to the config pins (full `76a2b822…0208fe`, lite `3848174…04cf5e`); `config.php`
  re-pinned (`target_version 1.14.0`, both `expected_sha256`), backup `config.php.bak-1.13.2`,
  lint clean. Doctrine order kept: id 4 (laptop, on AC) first — reported 1.14.0 at 03:48Z; id 2 at
  03:56Z. Post-rollout health: coverage 5/5 on both volumes of device 2, `agent_update_stalled = 0`
  on both devices, no release-related alerts. **Honest limit at the time: 1.14.0 contained the
  battery fix but this rollout could not prove it — the OLD (1.13.2) updater delivered it. The proof
  was deferred to the next release, run with the laptop deliberately on battery — and that drill was
  RUN AND PASSED the same night; see the F6-IS-PROVEN entry above.** F7 (staged-MSI cleanup) remains
  open.
- **b4 RE-DRILL RUN 2026-08-05, founder-witnessed — PASS. The b4 slice is COMPLETE.** Full record:
  [`PHASE_6_1B_B4_FIX_SLICE.md`](PHASE_6_1B_B4_FIX_SLICE.md) §5. Run against production
  `862a0e77…` with agent 1.13.2, policy still scoped to device 2 alone. **The trip was induced on
  `D:` — the operator's real OneDrive KFM volume, which under b3 held zero canaries and was
  entirely unwatched.** Rename → agent latch **45 s**; → operator-visible CRITICAL
  `Ransomware canary D: 1 (≥ 1)` at **96 s**; the stored alert row carries **no path, filename or
  extension** — instance is the volume root only; `C:` did not false-trip. **F3 proven against the
  exact b3 failing sequence:** the alert held open across six passes with no re-plant, and the
  in-flight latched `1` arriving 42 s AFTER the operator's resolve minted **nothing** — one alert
  row for the whole episode, where b3 produced two (one self-resolving phantom). Release came only
  after the human click: generation 0 → 1 with **every name, size and hash new**, all five old
  decoys deleted, all five new ones present. Velocity storm (8,880 files / 170 s) →
  **CRITICAL `8984 writes/min`** then **auto-resolved unattended** — the correct asymmetry observed
  in one sitting, canary latch `0` throughout. Coverage honest at **5/5 on both volumes** before,
  during and after. **Honestly NOT verified:** `rw_watch_overflow` was never provoked (0 samples
  ever — the 64 KB buffer coped); Safe Harbor ticket creation (external); the quiet-week duration
  criterion. Cleanup complete, zero open alerts. **Wider 6.1b enablement is now a founder decision
  resting on this evidence, not a blocked gate.**
- **HISTORICAL Stage B kickoff posture (multi-tenancy), ruled 2026-08-05 (Frankie): the staged path
  was adopted** — see
  [`STAGE_B_TENANCY_DECISION_BRIEF.md`](STAGE_B_TENANCY_DECISION_BRIEF.md) §6 (rulings T1–T5).
  Destination = row-level pool; selling vehicle until the trigger = instance-per-tenant (silo);
  the **tenancy-readiness rule is in force now** (permanent rule in `CLAUDE.md`); the pool build
  starts at signed tenant #6 or when instance-ops crowd product work; no second tenant on any
  shared model without a formal security review. **The following sentence is preserved as the
  2026-08-05 stopping point and is not current:** nothing was being built yet; 6.1b b3 was the active
  engineering thread and the wider-rollout gate was closed. The founder later pulled Phase 7 forward,
  the build and T-SR completed, and the gate opened client-by-client on 2026-08-10.
- **Phase 8.1 (Safe Harbor ticketing) DONE and LIVE** — signed service intake receives Milepost
  alert open/resolve events; verified end-to-end in production (open → ticket; resolve → auto-close
  when no human touched it, Safeharbor PR #3; replay dedupes). Readiness gate **R1** (first supervised
  approval) closed in production 2026-07-29 (approve → run → revoke → refuse, evidence in
  `docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md`).
- **Phase 6 opened** (kickoff spec #153). Readiness items closed: **R2** (1.6 R2 event convergence,
  #180), **R3** (agent-capability fleet visibility, #182), **R4** (scoped-token design approved,
  #183/#184). Builds shipped: **6.0a** script-signal alerts (MP-ALERT → alert → Safe Harbor ticket,
  auto-close; live proof recorded), **6.0b** disk-space + event-log signal sources (#165), **6.0c/6.2**
  Westy chat bubble (#157–#164), **6.2b** Westy Drafts (#188/#189), **6.2c r2/r3** Westy drafts
  automatic fixes + alert rules, born OFF (#193, #196/#197). UX sweep #163–#181.
- **6.1a AV/EDR posture sensor SHIPPED, DEFAULT-OFF** (#185 spec, #186 implementation) — sensing
  only; the 2.1 chain walked end-to-end a second time.
- **6.1d Bitdefender Security Gateway reader LIVE CANARY (`8west`)** — Milepost has an internal,
  read-only, tenant-allowlisted view for normalized GravityZone endpoint, MDR-incident component,
  and usage freshness evidence. Bitdefender credentials and provider parsing remain in the separate
  8 West Security Gateway; Milepost receives a dedicated HMAC identity with `read` scope only. This
  source shipped in PR #434 as `794ad3cc438382cc3772f69e86cc9735f3317a04` after green PR and
  main CI (`33461152877`, `33461561679`); protected audit `33462062488`, deployment `33462135355`,
  and zero-delta post-deploy audit `33462203389` passed with no migration and `config.php` untouched.
  Production activation followed on 2026-09-01: the separate gateway image pinned to
  `12f1685b02464da4191523b9e90279339ccff252` validated and activated the exact GravityZone Customer
  **8 West IT**, completed its first live read-only sync, and enabled the Milepost reader for exactly
  tenant `8west`. The first zero-device baseline and signed-in admin presentation passed with zero
  browser-console errors. A later manual sync recorded canary `8WV-FRANKIE`; direct read-only provider
  detail now confirms it is online, has policy **8 West IT - MDR recommended (workstation)** applied,
  and has EDR Sensor enabled. The endpoint is still not explicitly linked to its Milepost agent,
  recurring synchronization is not deployed, incidents remain unavailable, endpoint-specific MDR
  enrollment is unset, and provider license counters conflict with the visible endpoint. See
  [`PHASE_6_1D_BITDEFENDER_SECURITY_GATEWAY_READER.md`](PHASE_6_1D_BITDEFENDER_SECURITY_GATEWAY_READER.md).
- **6.1e Bitdefender Phase 2A Core LIVE CANARY (`8west`, 2026-09-05)** — tenant-allowlisted
  recurring sync with visible health/history, normalized endpoint detail with applied-policy /
  BEST / engine / module evidence, licensing / EDR / MDR evidence, action history, and one
  separately keyed, separately gated `quick_scan`. The gateway remains the provider credential /
  ID / task boundary. Milepost source: PR #438 merged as
  `552089587ad1bcadaf93586664bef08e98c7d4e3` (PR CI `33929626605`, main CI `33930137481`) and
  reached production inside the `e58af58` release (protected deploy `33933151592`); `config.php`
  then gained `actions_enabled=true` plus the `milepost-action-v1` identity for exactly `8west`
  (backup `20260905T030012Z-bitdefender-phase2a-actions-config.php`). Gateway: PR #4 (`5c8e019`),
  live-fix PRs #5 (`fbf7ef7`, the documented `network/computers` service answers 404 on our
  account; plain `network` works) and #6 (`f6e2590`, a finished subtask reports `errorCode "0"`);
  migration 003 applied after a checksummed backup; provider key rotated to a wider-scoped
  credential (`ref:gravityzone-2026-09-04-v2`) through the runbook's provision-disabled →
  validate → activate cycle; scheduler on for `8west` with automatic cycles at 02:13, 02:39,
  02:54, and 03:13 UTC. `8WV-FRANKIE` detail is complete: online, policy **8 West IT - MDR
  recommended (workstation)** applied, BEST `8.26.9.664`, EDR Sensor on, signatures current. Canary
  Quick Scan `act_c28a9f17…` (Milepost user 7) reached `succeeded` with an accepted provider
  receipt; the first attempt `act_8a5e0e42…` was a false failure caught and fixed by #6. Nineteen
  fail-closed API checks and a provider-outage proof passed. **Still open:** founder signed-in
  visual acceptance of the Phase 2A Security page; the provider-side `licensed=0` / `usedSlots=0`
  discrepancy (endpoint shows `attention_required` until Bitdefender/Rain explain it); endpoint↔agent
  mapping stays off; Policies, Packages, Quarantine, Incidents/MDR findings, Event Push,
  deployment, isolation, and uninstall remain separate approval-gated slices (the rotated key
  permits them; no code calls them). Gateway evidence: `docs/PRODUCTION_ACTIVATION.md` in the
  gateway repo. See [`PHASE_6_1E_BITDEFENDER_PHASE_2A_CORE.md`](PHASE_6_1E_BITDEFENDER_PHASE_2A_CORE.md).
- **6.1f Bitdefender Phase 2D deployment — RELEASED, canary SUCCEEDED (`8west`, 2026-09-13)** —
  Milepost-driven Bitdefender BEST deployment to managed Windows endpoints, with the original admin-only authorization amended to admin/tech in the operational closeout,
  behind three default-off gates. Milepost: PRs #475/#476/#477 (contract, ledger schema, agent
  channel, UI, compiled installer), #479 (reconcile: provider evidence drives
  `awaiting_enrollment → policy_applied → edr_active → succeeded`; ask-when-unsure match
  confirmation; ledger links applied before scoring), and the four fixes the first real canary
  click forced — #480 (card reaches the workspace layout), #481 (intent-id prefixes), #482 (deploy
  identity may POST the installation-link route), #483 (agent reports walk the agent-side ladder;
  recovery from a finished job), #484/#485/#486 (agent 1.25.1/1.25.2 and their guard pins) — released as `1e688acc…` (protected deploys `34733854194`,
  `34738654032`, `34739869553`, `34740927589`, `34741987861`). Migration `bitdefender_deployments`
  applied by protected run `34731186096` (S1 verified). Gateway (`8_west_it_security`): PR #9
  (`ee1dd971…`, Packages API + installation links behind the `deploy` scope), #10 (classified
  audit + WARN for a failed catalogue read), #11 (vendor-shape flag decoding), #12 (activation
  record); live image `f5a60641…`, migration 004 applied, identity `milepost-deploy-v1`. Agent
  1.25.0 (signed run `34737089854`) shipped the installer; 1.25.1 (signed run `34743163648`)
  corrected the downloader stub's silent invocation (`/bdparams /silent silent`); **1.25.2** (signed
  run `34744356542`) keeps the stub's own file name, which the stub reads its package from. Canary:
  FRANKIE_DESKTOP (agent 2), deployment `5` — installed 07:16:58–07:19:58 UTC (agent 1.25.2, exit 0, publisher trusted), matched high at the next gateway sync and walked awaiting_enrollment → policy_applied → edr_active → succeeded at 07:26:28 UTC on GravityZone's evidence (Default policy applied, BEST 8.26.9.664 current, antimalware and EDR sensor on; this endpoint reports license_state=active). The company-level
  licensing discrepancy (`usedSlots=0`) stays with Bitdefender/Rain Networks; this endpoint itself
  reports `license_state=active`.
  Follow-ups: cron reconcile pass; DB-backed test of `bd_deploy_reconcile`; one-row-per-reference
  link table with a unique key; administrator unlink; gateway mapping flag; 1.25.1 templates
  placed on the server for future enrollments (the fleet stays on 1.24.0 until then). Record:
  [`docs/PHASE_6_1F_BITDEFENDER_PHASE_2D_DEPLOYMENT.md`](PHASE_6_1F_BITDEFENDER_PHASE_2D_DEPLOYMENT.md).
- **6.1b ransomware-canary DESIGN complete** (#187 — design + threat model only). **Implementation
  APPROVED (Frankie, 2026-08-02): "approve 6.1b, D1–D5 as recommended"** — all five §9 review asks
  adopt the recorded recommendations (ruling recorded in the design doc §9). Sprint shape
  b1 portal chain → b2 agent → b3 founder-witnessed drills, the 6.1a/6.1c template.
  **b1 SHIPPED** (#222, merge `5ea274e…`, CI run 30772193230 green, founder-merged 2026-08-02):
  the sensor_rw_canary policy chain, the two ruled default rules, the D4 trip_open latch
  handshake, the capability row, Westy schema/vocabulary, hermetic suite (32) + the closed-world
  SENSING-ONLY guard. Merged to main; rides the next protected deploy.
  **b2 SHIPPED** (#223, squash `5090662c…`, PR CI run 30774552716 green, merged 2026-08-03 UTC
  under the founder's standing merge authorization of 2026-08-02): agent **1.12.0** — RwCanary.cs
  (per-device deterministic canary identities, the §4.4 read-hash-read trip rule, the D4 latch
  with a portal-must-know race guard, count-only FileSystemWatcher velocity; canary map endpoint-
  only), collector/Worker wiring on the 6.1a pattern, capability advertised (set 13 → 14) and the
  registry minimum recorded null → 1.12.0 (R3 doctrine). Harness 360 → 391 ALL PASS; every moved
  pin moved deliberately (ci.yml, 2.1/6.1a/6.1c/r3 guards, capabilities_test 35 → 36).
  DEFAULT-OFF by omission end to end — no policy anywhere enables it, nothing is planted or
  sampled.
  **1.12.0 INSTALLED + PINNED IN PRODUCTION 2026-08-03 03:29Z** (founder-executed): the signed
  templates built from `f71d89db…` (sign-release run `30778889457`) are placed in the trusted
  installers directory and `config.php` now pins them — `agent_update.target_version 1.11.5 →
  1.12.0`, `expected_sha256` full `9393d693…` / lite `8c758389…`, both verified MATCH against the
  on-disk bytes (the `resolve_agent_update()` trust anchor). Artifacts verify Authenticode
  **Valid**, signer `CN="8 West Ventures, LLC"`, leaf `F9124513…`, RFC3161-timestamped. Rollback
  preserved: `*.bak-1.11.5` artifacts (hash-verified to hold genuine 1.11.5 bytes) +
  `config.php.bak-1.11.5` + `config-20260803T032937Z.php`; artifacts and config must roll back
  **together** (coupled through the hash pin). `fleet_wide` stays `false` — canary opt-in only.
  **The same change re-pinned `installer_delivery.allowed_thumbprints` `9E988977… → F9124513…`,
  fixing a live enrollment defect** — see the next bullet and Phase 1D §9.
  **Canary dogfood rollout DONE — both devices on 1.12.0, doctrine order kept** (verified
  2026-08-05 against the live portal + audit trail): id=4 8WV-FRANKIE opted in first
  (`UPDATE_AGENT_VERSION target=1.12.0`, seckcey, 2026-08-03 03:31:27Z — two minutes after the
  production pin), id=2 FRANKIE_DESKTOP 42 minutes later (04:13:22Z) after id=4 reported; its
  on-device update fired at 04:13:44Z (`state.json LastUpdateAttempt`; installed binary
  `1.12.0+f71d89db`, VerifyFailCount 0). Both agent pages report **1.12.0 · up to date**, both
  online.
  **b3 founder-witnessed acceptance drills RUN 2026-08-05 — the chain PASSES, THREE DEFECTS FOUND**
  (full record + evidence: [`PHASE_6_1B_B3_ACCEPTANCE_DRILLS.md`](PHASE_6_1B_B3_ACCEPTANCE_DRILLS.md)).
  Prerequisite first: b1 was **not** in production (`0790a778…` predates merge `5ea274e…`), so a
  founder-authorized protected deploy advanced production to
  `604f56a1970d93d8c0dfd0119a20ae2c9e016774` (audit `30989320194` AUDIT OK; deploy `30989450823`
  DEPLOY OK; backup `20260805T083306Z`; `migration=none`). Policy scoped to device 2 alone
  (`POLICY_ASSIGN_ADD policy=10 scope=device:2`). **PASSES:** plant (spec sizes, plausible names,
  `Archive`-only attributes, map endpoint-only); canary trip detected **09:11:06Z — inside one
  interval** → CRITICAL `Ransomware canary C: 1 (≥ 1)` carrying instance = **volume root**, with no
  path or canary-map leakage; latch `Tripped→Acked` 09:13:07Z and **held** (no self-clear, no
  re-plant while open); operator resolve → release + **re-plant at generation 1, all-new
  names/sizes/hashes**, old canaries deleted; velocity 30,100 files/150 s → CRITICAL
  `36106 writes/min (≥ 200)`, canaries did **not** false-trip, and velocity **auto-resolved
  unattended** — the correct asymmetry. **DEFECTS: F1 (SEVERE)** — `DocumentRoots()` builds literal
  `\Users\<user>\{Documents,Desktop}` paths and does not resolve OneDrive **Known Folder Move**, so
  on a KFM machine (the M365 default, including this one) the sensor guards leftover shells while
  the real documents sit unwatched; the agent's own state proves it (`V|D:|0|0`). **F3 (SEVERE)** —
  a canary alert **auto-resolved with no human action** (two alerts, one operator click): the rule's
  `clear_min` defaults to `for_min = 0`, so D4's no-auto-resolve promise is enforced only by agent
  latching, and an in-flight sample after an operator resolve mints a duplicate that self-clears.
  **F2 (MODERATE)** — only 3 of 5 canaries planted; failures silently swallowed, no coverage
  telemetry. Safe Harbor ticket creation was **not** independently verified (external service), and
  the quiet-week criterion is a duration test not yet run. **Wider enablement stays BLOCKED on
  F1 + F3; a b4 fix slice needs founder approval.** All drill artifacts were cleaned up.
- **Enrollment allow-list defect FOUND + FIXED 2026-08-03** (during the 1.12.0 install):
  production `installer_delivery.allowed_thumbprints` pinned `9E988977…` while the served 1.11.5
  MSI was signed with leaf `CA2E0C8D…`, so `id_manifest_response()` handed the bootstrap an
  allow-list that could not match the artifact it served — **fresh enrollment was failing closed**,
  silently, for an unknown period. Azure Trusted Signing leafs are ~3-day certs (1.11.5's:
  2026-07-31 → 2026-08-03), so this pin goes stale on **every** signing run. Re-pinning the
  thumbprint is now a REQUIRED step of every agent release — recorded as a standing rule in
  [`docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`](PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md) §9.
  Self-update was never affected (it pins `sha256`, not the thumbprint).
  **Corrected delivery path VERIFIED 2026-08-05 (dry run from a real endpoint; full install
  deliberately deferred).** A fresh deployment link (kid=37, `TEST-` prefix, expires 2026-08-12)
  was generated in the live portal and the bootstrap's exact verification sequence was replayed
  from an endpoint over the real ticket-authenticated path — stopping short of `msiexec`:
  `installer_manifest.php` now emits `allowed_thumbprints = [F9124513…]` with
  `expected_publisher "8 West Ventures, LLC"`, `required: true`; the served
  `installer_artifact.php` bytes measured 24,477,696 with SHA-256 `9393d693…` (equal to the
  config pin), Authenticode **Valid**, signer `CN="8 West Ventures, LLC"`, leaf `F9124513…` ∈
  the manifest allow-list, RFC3161-timestamped. Every gate the defect broke now passes; the
  `msiexec` + enroll steps (never affected by the defect) were **not** exercised — no
  never-enrolled Windows machine was on hand (the Hyper-V lab VM is Ubuntu; a plain
  uninstall/reinstall of a dogfood device would resume its saved identity rather than enroll
  fresh, and wiping id=4's state before the b3 drills was rejected). Founder decision
  (Frankie, 2026-08-05): record the dry run, defer the full install test — the next real
  enrollment on a never-enrolled Windows machine completes the record (Phase 1D §9 note).
- **6.1c governed host isolation COMPLETE** — design + founder rulings D1–D5 (#198), implementation
  spec (#199), **i1** portal chain (#200, merge `65d1ecf3…`; protected migration applied, run
  30676366079), **i2** agent 1.11.0 (#204, signed, dogfooded), **i3** founder-witnessed drills 1–9
  **ALL PASS** (#214) after the six-take remediation saga (agents 1.11.1–1.11.5, #207–#213 — the
  take-5 stranding and its never-strand-again repairs are recorded in the spec §6a). Findings
  **F1+F8** fixed in #215 (merge `4e83b2b2…`; surgical single-file deploy 2026-08-02, record §6d via
  #219). Agent fleet: **1.11.5** on both dogfood devices. **Founder items open:** the recorded toggle-off
  call on the two isolation actions (currently `is_enabled=1`); the **i5** backlog finding (the
  updater never surfaces persistent MSI-engine failures). **Alerts 188/191 RESOLVED** (founder,
  2026-08-02). The **F3** decision is RESOLVED (Frankie, 2026-08-02): keep
  the repair tunnel — pre-existing RustDesk/Tailscale flows surviving isolation are the intended
  remediation channel (spec §6c). Isolation fleet state verified 2026-08-02: **zero agents
  `isolated=1`**.
- **Suite SSO (8 West ID → suite apps):** CLAIMS_CONTRACT_V1 ratified at rev 2 by both sides
  (#194/#195 portal draft + rev 2; #210 the 8 West ID ratification). Portal side merged: map users
  by immutable `sub` + audit every deny (#216), parity-review hardening (#217), refuse `readonly`
  (#218). **DEPLOYED 2026-08-02** (superseding the "undeployed" wording earlier the same day):
  founder-dispatched protected deploy run `30768137552` (audit run `30768067864` OK; three prior
  dispatches `30767334647`/`30767520957`/`30767959369` failed and were retried) advanced production
  full-tree to `0790a7788fbe5dc0ad5250d59959e7daf61317f5` at 21:33 UTC (receiver backup
  `20260802T213332Z`; `deploy-state/current.sha` read directly). Verified against deployed bytes
  2026-08-02: deployed `lib/auth.php` is byte-identical to the repo at `0790a778…` (SHA-256
  `492db448…dcc00`), `suite_sso.enabled => true` in production `config.php`, and the hermetic
  `suite_sso_email_test.php` passed **15/15 on the production PHP CLI against a copy of the
  deployed `lib/`** (never the live tree — the suite swaps `config.php` while it runs).
  `users.suite_subject` EXISTS in the production DB (varchar(64), UNIQUE, nullable — measured via
  `SHOW COLUMNS`); **paper-trail gap:** no migration receipt or dated DB backup was found for its
  application in `deploy-state/backups/` or `founder-backups/` (the two 2026-08-01 receipts are
  both 6.1c) — the founder must confirm how/when it was applied and backfill the record.
  The three Fable-side asks are now VERIFIED by direct read of the deployed 8 West ID code
  (`/srv/8west/apps/ewid/current/lib/auth.php`): `8west:tenant` is emitted unconditionally on
  every token; `sub` = `t{tenant_id}u{user_id}` (immutable numeric IDs); the tenant slug is
  UNIQUE, keyed by immutable tenant id, and no ewid code path updates `tenants` after creation.
  The Mission Control tile IS registered in the live ewid products registry →
  `https://mc.8westit.com/auth/suite` (cookie `.8westit.com`, Secure, SameSite=Lax).
  **Mission Control's side is LIVE too** (Fable, 2026-08-02, verified): its disabled path is
  `abort(404)`, so the 403 that `GET /auth/suite` returns without a valid `ewid_token` cookie is
  the fail-closed deny of an ENABLED endpoint, not a kill-switch (`/up` → 200; cookieless and
  garbage-cookie probes both 403). The founder walked tile → dashboard live. The `mc-pilot`
  identity exists and was verified in the ewid DB: user 5, `client_owner`, tenant 2 = `mc-pilot`,
  all four products granted. Milepost's boundary verified against the deployed bytes: customer
  roles (incl. `client_owner`) are refused at SSO with `role_not_admitted` — no customer login
  can land in Milepost even though the pilot tenant carries the `milepost` product grant.
  **The pilot walk is DONE and the SSO thread is CLOSED** (founder confirmation, Frankie,
  2026-08-02): the tile → dashboard → inbox connect → judged-message walk was completed with
  Mission Control's side live. Suite SSO (8 West ID → the suite apps) is COMPLETE across both
  products; the only loose end carried forward is the `users.suite_subject` receipt backfill
  noted above.
- **Production:** full-tree at `d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36` (PRs #282 + #283 — the
  Phase 7 T-2 tenancy release, 2026-08-09). **The `phase7_t2_tenancy` migration was applied to the
  production database by the protected mechanism as its fifth pinned catalog entry** — the first
  migration since 4A.8 to go through the pinned path rather than a founder SSH session. Read-only
  audit `31322244229` returned `AUDIT OK` (live tree matched `85f9b274…` exactly, and the run printed
  the full T-2 migration plan from the freshly installed server-side runner); deploy `31322321050`
  took a verified logical DB backup FIRST
  (`milepost-dbbackup-20260809T155358Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.sql`, 29,932,682
  bytes, SHA-256 `e91766643eddae778a158c2e5b49dd96f60119e0294704c599f1c52db9271c41`), then reported
  `MIGRATION APPLIED` — the `tenants` anchor table created with the reserved 8 West house tenant
  (id 1, slug `8west`, `active`), every pinned `tenant_id` column, foreign key and composite unique
  verified exact across the sixteen scoped tables, all existing rows preserved — receipt
  `milepost-migration-receipt-20260809T155358Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.json`
  (`verification: ok`, checksum equal to the repository-pinned executable-section digest) — then
  `DEPLOY OK` at `d902a4b…` with receiver backup
  `milepost-backup-20260809T155406Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.b9DGQM`. The
  server-side tooling (migration_lib.sh, remote_migrate.sh, confirm_migration.sh, and the new
  apply_phase7_t2_tenancy_migration.php) was installed to `/srv/8west/apps/milepost/deploy/` by the
  founder immediately before the runs, with the replaced files backed up to `.bak-20260809` and every
  installed file SHA-256-verified byte-identical to the repository. `config.php` untouched. Verified
  by execution, not by the banner: public `/login.php` returned HTTP 200 in 0.16s ON the new schema —
  that request runs `SELECT * FROM users` through `tenant_resolve()` reading the brand-new
  `users.tenant_id` column, the single riskiest statement of the migration — and the application
  error log shows zero fatals and zero tenancy refusals after the deploy.
  Superseded `85f9b274c612b55411147372a730d0988c77a556` (PR #280 — both audited
  installer-evidence and Wake-on-LAN verdict paths now fail closed). Installer drift cannot report a
  healthy artifact unless the evidence envelope and artifact record pass the same strict validation
  used by `installer_manifest`; malformed or duplicate evidence is rejected. A Wake is reported sent
  only after its job has a confirmed successful finish (`done`, exit code 0, valid `finished_at`), so
  queued, failed, and unclaimed jobs cannot be mislabeled as “packet sent, no response.” Protected
  pre-deploy audit `31291016741` returned `AUDIT OK` from exact baseline
  `f9ce4cfa1505db9f10e91736cdfcb467f54d35b7`; deploy `31291052428` returned `DEPLOY OK` with exactly
  three deployable files changed and receiver backup
  `/srv/8west/apps/milepost/deploy-state/backups/milepost-backup-20260809T024728Z-85f9b274c612b55411147372a730d0988c77a556.sWD3Rm`.
  This deploy used `migration=none`; `config.php` remained untouched at SHA-256
  `8698033975afc06553e9c989af988d700844c966201ff33c79b98484c5039cb9`; no rollback. Post-deploy
  read-only audit `31291093047` returned `AUDIT OK`, with production state exactly at `85f9b274…`,
  zero changed/deleted deployable files, and the same config hash. Public checks returned HTTP 200
  for `/login.php`; `/logout.php` followed two redirects and finished HTTP 200 at
  `https://id.8westit.com/login.php`. (The next `expected_current_sha` is tracked in ONE place —
  the Phase 1E row's trailing **Next** pointer — after this duplicate pointer was caught stale,
  four releases behind, on 2026-08-09.)
  Superseded `f9ce4cfa1505db9f10e91736cdfcb467f54d35b7` (the email-login slice and its corrected migration
  ordering; protected deploy `31290372685` returned `DEPLOY OK` after the separately applied schema
  correction, and the protected deploy itself used `migration=none`). Superseded
  `e6b4a842ba9532982fe8e7daa4ee8b9137b089ca` (PR #278 — the first installer/WoL audit slice;
  protected deploy `31289677639`, later found incomplete by adversarial review). Superseded
  `c555093cdd36137f8ef9d17b262b0d83553422e8`
  (PR #277 — the tenancy binding slice; audit/deploy completed 2026-08-09 at 00:11Z, receiver backup
  `20260809T001105Z`, `migration=none`, `config.php` untouched, no rollback; all four online agents
  checked in through the binding heartbeat path with zero PHP fatals and zero logged tenancy refusals).
  **SIX 2026-08-08 deploys went unrecorded while they happened** (PRs #268/#270/#271/#272/#274/#276);
  `CURRENT_PRODUCTION_SHA` sat five releases behind the running server. That is the SECOND such drift
  in one day — the first was corrected that morning — and it recurred because every deploy was
  validated against the HOST rather than against this file, so nothing ever failed.
  Superseding `4d56a5944b0ea78e71914ce6e80aff0c425b907b` (PR #268 — Milepost logout
  now clears the local session through 8 West ID and returns to the central login). Read-only audit
  `31276310455` reported `AUDIT OK: live deployable tree matches expected_current baseline`; protected
  deployment run `31276354147` reported `DEPLOY OK` 2026-08-08T20:13Z. Receiver backup
  `milepost-backup-20260808T201316Z-4d56a5944b0ea78e71914ce6e80aff0c425b907b.SSHssB` contains
  `deploy-receipt.json`; `migration=none`; `config.php` remained untouched at SHA-256
  `8698033975afc06553e9c989af988d700844c966201ff33c79b98484c5039cb9`; no rollback. A public
  unauthenticated request to `/logout.php` followed two redirects to `https://id.8westit.com/login.php`
  and finished HTTP 200. Those later tenancy and Westy changes have since reached production; this
  paragraph remains historical evidence for the logout release only.
  Superseding `1cc9ced618aaf5db1f867c3173250ffdbed1a4d3` (the 2026-08-08 Wake-on-LAN resolution
  fix — PR #264: wake targets and senders resolve from LAN discovery when `agents.local_ip` is blank.
  Both LAN test suites were repaired and wired in. Audit `31263172477` `AUDIT OK`, protected deployment
  run `31263231821` `DEPLOY OK` 2026-08-08T14:57Z, receiver backup `20260808T145742Z`;
  `migration=none`, `config.php` untouched, no rollback. The deployed resolver was executed against
  production data and resolved a real wake for RPM-001 to sender RPM-DC1; zero PHP fatals and zero
  HTTP 5xx followed.)
  Superseding `41fef3aee45d3ef5943f327757f8f2d5ab2281f0` (PR #263 — suite-wide MFA authentication
  evidence; deployment runs `31253849934` / `31253876204`, 2026-08-08T10:56Z). **That deploy was
  live but never recorded** — `CURRENT_PRODUCTION_SHA` and both current-state documents sat two
  deploys behind the running server until this entry, and the gap surfaced only because the next
  deploy read `deploy-state/current.sha` off the host rather than trusting the repo. The guard
  checks that the docs agree with the constant, not that either agrees with production.
  Superseding `587e14e97d33eae4796d51c4df54917a9e3a9c43` (the 2026-08-08 device-page
  and Westy-chat UX slice — PR #258: the device page no longer drags itself down while a job runs, and
  the Westy chat survives navigation; audit `31248563927` `AUDIT OK` then protected deployment run
  `31248590067` `DEPLOY OK` 2026-08-08T08:32Z, receiver backup `20260808T083202Z`; `migration=none`,
  `config.php` untouched, no rollback).
  Superseding `fa2b6db55db9ec4dbaf53e0a6a7ab515829766c8` (the Westy
  restoration — PRs #259 + #260: the reply schema shrunk under the provider's compiled-grammar limit
  that was refusing EVERY chat, plus real failure-reason logging on `assistant_chat.php` and
  `installer_manifest.php`; audit `31245259593` `AUDIT OK` then protected deployment run
  `31245305521` `DEPLOY OK` 2026-08-08T07:03Z, receiver backup `20260808T070342Z`; `migration=none`,
  `config.php` untouched, no rollback).
  Superseding `29d5f5eab28c0985318a2c033fd40ad058e09a7e` (the 2026-08-07 avatar
  CSP fix — PR #257; protected deployment run `31214975970` `DEPLOY OK` 2026-08-07T20:15Z, receiver
  backup `20260807T201459Z`), and before it, all
  on 2026-08-07 and all now historical: `8ef68744cc3091fa7a43b9a37e1afac249e65091` (run
  `31154615603`, backup `20260807T063816Z`) and `a9020ac7c93bb78ecc7e4c6316b5b103f484dd9a` (run
  `31147442688`, backup `20260807T042719Z`), which superseded
  `5fbd91c39c20895e454ced6c83a24d8a934861f0` (the app-drawer
  deploy, receiver backup `20260807T033342Z`; superseding
  `530bfa55f0fc2b73fd8e66c15dddcf56f22c72ba`) (the 2026-08-06 6.3b
  compliance-pack deploy, receiver backup `20260806T092927Z`; superseding
  `68882d837ad83ac648ce716c5201cbf117427695`) (the 2026-08-06 6.2
  slice-a hotfix — PR #241, the `cfg()`-arity fix; receiver backup `20260806T072422Z`. It superseded
  `01ea3627904ecb6453735730bf493fd246d461b6`, the slice-a surface deploy that carried the fatal, which
  in turn superseded the F6 release
  `e86351fc262e50be1a6a219314b76013364fc707`.) Superseded detail below: `e86351fc…` (the 2026-08-06 F6
  deploy — see the F6 bullet; superseding `862a0e77103ff2397e0744a625425cb02feac633` (the
  2026-08-05 b4 fix-slice deploy), `604f56a1970d93d8c0dfd0119a20ae2c9e016774`
  and, before it, the 2026-08-02 21:33 UTC deploy `0790a7788fbe5dc0ad5250d59959e7daf61317f5`,
  which included the earlier surgical `portal/lib/isolation.php` content from `4e83b2b2…` —
  spec §6d).

**Previous entry (2026-07-27):** **Phase 4A.7–4A.9 deployed to production + the Phase 4A.8 assistant-approval
migration applied** (PR #146 — approval coverage roll-up, assistant activation bound to the version-bound
approval gate, and computed production readiness; the three hermetic suites re-verified 46/43/38 checks
green on the production PHP CLI). Production advanced to `8a5a4fab73d7404dd9feb50167b376aaf38877e6`
(founder-dispatched protected deploy, receiver backup `20260728T015051Z`; the remote state file was read
directly and reports this SHA). The same protected run applied the Phase 4A.8 migration
(`phase4a8_assistant_enum`; receipt `20260728T015047Z`, verification `ok`; full database backup taken first
with its SHA-256 recorded; the applied artifact's executable-section SHA-256 is byte-identical to the
repository-pinned value). **The assistant is now approval-gated in production with zero approvals granted —
`automation_approval_decisions` has 0 rows: nothing was approved, enabled, or activated, and all autonomous
dispatch stays OFF.** Recorded in the same pass: the two previously unrecorded 2026-07-22 evening deploys —
`2b9a5531c8fcd0fa655ae7abc4f271409ac52ddd` (PRs #142 + #144 — 8 West ID SSO + config fix) and
`973bc1d799ea365b6b378101d446503bfb40e866` (PR #145 — suite settings sync: theme + avatar follow the 8 West
ID token claims), both since superseded; production sat at `973bc1d7…` until tonight's deploy (the receiver's
changed-file manifest confirms it). Earlier entries follow.

**Previous entry (2026-07-21): rounds 13–14 deployed: the hosted macOS one-liner installer
(Phase 7 Slice 7.1b Stage 1) is LIVE and ENABLED.** Round-13 (PR #116) shipped
`portal/public/mac-install.php` + the Add-Computers Mac one-liner **dark behind the DEFAULT-OFF
`mac_agent.enabled` switch**, advancing production to `a8e41d86ca66bd4245e31a1c77a73ffaad005a97` (audit
`29818000583` AUDIT OK; deploy `29818629122` DEPLOY OK). The same day, founder-executed (Frankie) via SSH:
the cross-compiled arm64+amd64 agent binaries were staged in `…/current/installers/mac/` (outside the
DocumentRoot, drift-excluded like the MSI templates) and **`mac_agent.enabled` was flipped ON in production
`config.php`** (backup + lint; a production config change, not a repo change). First dogfood enrollment
succeeded end-to-end via the one-liner — the Mac appeared on the Dashboard, exposing a double-enroll race
(daemon + `-once` both minted identities → two rows). Round-14 (PR #117) fixed the ordering (enroll before
daemon start; guard-pinned) and advanced production to
`817143f559f22d627b7b7a17c6df7cdde46830b1` (deploy `29822213134` DEPLOY OK; now historical — round-15, the
2026-07-21 UX sweep PR #126, `b6e665220c972ac047a3517fa3e6e188349a42b9`, deploy `29874695917` DEPLOY OK,
then round-16, the outbound-email verify path PR #128, advanced production to the current
`bd8e78f9b61084292657e928744e100226f52b69`, deploy `29877646122` DEPLOY OK — founder-dispatched after a
truncated-SHA dispatch `29877328570` was correctly REFUSED by the fail-closed gate). Scope of the enablement:
presence + inventory only — the Mac agent has **no execution surface** (no jobs, no remote-in; that is
Slice 7.2). Previous entry (round-12, same day) follows:

**Round-12 deployed: the multi-provider AI Automation Assistant**
(PR #107 — per-request Claude / ChatGPT / Grok → model → effort selection validated server-side, three
providers behind one dispatch, editable generated scripts) advanced production to
`574c331a923cd3651cbce56f032dda7d35811867` (see the Phase 1E row). It shipped dark behind the DEFAULT-OFF
`ai.enabled` gate and was then **ENABLED the same day (2026-07-21, Frankie-authorized)**: `ai.enabled` was
flipped on in production `config.php` with Claude, ChatGPT (OpenAI), and Grok (xAI) keys — all three verified
against each provider's live `/v1/models` **and** a successful generation on each. Per-account model IDs were
corrected via the `providers.<p>.models` config override (no code change / no deploy): Anthropic =
opus-4-8 / sonnet-5 / fable-5; OpenAI = gpt-5 / gpt-5-mini / o4-mini; xAI = grok-4.5 / grok-4.3 /
grok-4.20-0309-reasoning. **Scope of this enablement: the generate/analyze scripting HELPER only** — it
returns text/structured reviews and executes nothing; it flips no automation. Phase 4 automation
(`automation.*`) and any autonomous execution remain OFF, and the Phase-4A rule stands: the AI assistant is
not "production-ready" in the full Phase-4 sense until 4A audits it. (`config.php` is server-side and
gitignored; this enablement is a production config change, not a repo change.)

**Production switch changes (2026-07-21, Frankie-authorized) — recorded for the honest scoreboard.** Same
day, three more DEFAULT-OFF surfaces were changed in production `config.php` (a server-side change, not a
repo change): **baseline-anomaly alerting was ENABLED** (`alerts.baseline = {severity: warning, metrics:
[cpu, mem]}`; the `alerts.enabled` master was already on) — it will open `baseline:cpu` / `baseline:mem`
alerts once devices have ~14 days of learned baseline; and the two automation master gates were **ARMED** —
`automation.enabled` (event-driven self-healing) and `automation.scheduled_enabled` (scheduled-script
dispatch) flipped true. **Arming runs nothing by itself:** at the time production had **0 enabled schedules,
0 enabled automations, and 0 `automation_approval_decisions` rows**, and both autonomous dispatchers still
refuse without a version-bound approval — so no script self-heals or runs on a schedule until an operator
individually enables a rule/schedule **and** approves its exact revision (Automation Approvals). `tools.enabled`
(Governed Quick Actions) was already on. Dependency-aware alert suppression (2.3 slice 3) has **no config
switch** — it activates when an admin authors an `alert_dependency` policy in the UI. **This does NOT complete
Phase 4 / 4A:** the audit + controlled-activation work stands and no automation is production-ready; arming the
masters changes the posture from *contained* to *armed*, nothing more. Earlier the same day: **round-11 deployed
and the Script Library v1.1 catalog became operational in production**: PR #103 (typed, self-diagnosing
import errors; sticky import action bar; UX-sweep backlog) advanced production to
`632aaa7c03fe1b1d2d6cfd83bd776294e2cf53f6`, and the **2026-07-04 script-metadata migration was applied to
the production database**
(founder-executed 2026-07-21 after a verified full backup — detail in the 1E row; the diagnosable
import failure it fixed is why PR #103 exists). First real import completed: 18 catalog scripts in
the production library with correct risk/review/provenance metadata. **Governance (founder decision,
Frankie, 2026-07-21): after the v1.0 declaration, routine approvals are Frankie-only — Mary is no
longer a required approver.** (CLAUDE.md and the active gate docs were aligned in the dedicated
governance slice later the same day; the four guards referencing the pair needed no changes — their
references are historical comments and one approval-wording regex that already accepts the new text.) Earlier the same day: round-10 deployed — the Script
Library v1.1 built-in catalog (PR #101 — 40 curated scripts, code-defined, admin import-on-demand;
imports are inert library rows, activates nothing) plus PR #100 (privacy-safe sanitized pageview
analytics on the shared layout + login page) — advancing production to
`e6a08ee6f07cdb22dda5affb4a40a071443fe4c2`, since superseded by round-11. The day before (2026-07-20): **PRODUCT v1.0 DECLARED** (see the v1.0 section immediately
below). Earlier that same day (2026-07-20): **the dogfood fleet self-updated to the SIGNED agent 1.6.1**
via the built-in path (sign-release run `29715740616` at `4e0de2e0…`; 3 of 4 online devices updated
autonomously, 1 by operator click — v1.0 prerequisite **P5 SATISFIED**, with the fleet-wide-not-canary
deviation recorded in the proposal's P5 row). Earlier still (2026-07-20): the round-9 release deployed
(PR #83: Phase 2.4 slice 3, acknowledge from the NOC board — the ack delegates to the existing reviewed
`alerts_action.php`; plus the v1.0 proposal rows refreshed); production then advanced to
`8405e8e04249387f2e9ef9d278724b49a4a071cf`, since superseded by round-10 (see the Phase 1E row). On 2026-07-19:
round-8 (PR #81, Phase 2.3 slices 2–3 — baseline-anomaly alerting + dependency-aware notification
suppression, both DEFAULT-OFF and still unconfigured in production), round-7 (PR #77), the
**first production-signed release** (`sign-release.yml` run `29684322892` under
`CN=8 West Ventures, LLC` — see the Phase 1C row and the Production Authenticode section), and
**immutable installer delivery going LIVE** (Mary + Frankie approved; verified by a fresh dogfood
enrollment — see the 1D row). The wider-rollout gate stays CLOSED — its prerequisites (signing,
immutable delivery) are now met, but widening rollout remains its own founder decision.
*(Historical, true as written on 2026-07-19. That founder decision was made on **2026-08-10**: the
gate is now **OPEN, client-by-client with per-client approval** — see the Authenticode section below
and [`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md) §4.)*

---

## AUTOMATION IS RUNNING IN PRODUCTION — measured 2026-08-08 (record correction)

**Scheduled script automation has been dispatching autonomously across the fleet since 2026-07-30.**
This document previously stated the opposite in several places. Those statements were true when
written (2026-07-21 and 2026-07-27) and were overtaken by founder action on 2026-07-29/30 that was
never recorded here. The system behaved correctly throughout; **the record was wrong**, and it was
found only by counting rows in production rather than by reading this file.

**Measured directly from production on 2026-08-08:**

| Fact | Value |
|---|---|
| `automation.enabled` / `automation.scheduled_enabled` | **both true** |
| Enabled schedules | **6** (5 of them `scope_type = global`, i.e. every enrolled device) |
| Enabled event-driven automations | **1** — `Low disk → clear temp`, scoped to device 1 |
| `automation_approval_decisions` | **19 rows**, all by user 1, 2026-07-29 → 2026-07-30 |
| PowerShell jobs dispatched | **1,005 all-time**, ~90/day since 2026-07-30 |
| Outcome | 957 `done`, 44 `queued`, 3 `expired`, 1 `error` |

**The approval gate worked exactly as designed.** Every schedule was approved individually, and so
was every script it runs, each bound to its exact revision fingerprint. Decision id 4 is a
*rejection* — evidence the flow was genuinely exercised rather than rubber-stamped. Nothing
self-activated: `is_enabled` was set deliberately, and each activation is traceable to an approval
minutes before it.

**What this changes.** Milepost **does** take autonomous action on endpoints today: approved scripts
run on a timer against client machines without a human in the loop at run time. That is a legitimate
founder decision, correctly gated — but it is a materially different posture from the one recorded at
the v1.0 declaration, and any statement that Milepost "takes no autonomous action" is now false.

**Two findings recorded, neither a defect in the gate:**
- **The `Low disk → clear temp` automation cannot fire.** It is scoped to device 1
  (`DESKTOP-UNAR4O1`), which last ran a job on 2026-07-06. `automation-run.log` reports
  `done. nothing to do` on every pass. It is enabled and inert — worth re-scoping or disabling so
  "enabled" means something.
- **Global-scope schedules queue PowerShell jobs to the Mac.** Agent 9 holds 32 jobs queued since
  2026-07-30 that it will never claim — the Mac agent has no execution surface by design. Harmless,
  but it accumulates forever and makes the queue depth misleading.

**The standing lesson.** A guard can check that documents agree with each other; nothing in the
repository can check that either agrees with the running system. The same gap put the recorded
production SHA two deploys behind reality on the same day. Measure production before asserting its
posture.

---

## PRODUCT v1.0 DECLARED — 2026-07-20 (founder-accepted)

**Milepost v1.0 is declared, with both founders' acceptance.** This is the founder declaration the
product-version rule requires — an infrastructure milestone never earned the label by itself, but the
full boundary + acceptance process is now complete:

- **Boundary approved** (Mary + Frankie): [`V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](V1_0_RELEASE_BOUNDARY_PROPOSAL.md)
  flipped to APPROVED on merge of PR #93 (2026-07-20).
- **Hard prerequisites P1–P6 all SATISFIED** — P1 production signing, P2 immutable delivery, P3
  `service_secret` rotation (evidence-verified), P4 DB-credential replacement (verified), P5
  fleet-proven signed self-update to agent 1.6.1, and P6 the founder acceptance pass.
- **P6 acceptance pass:** executed against production and **accepted by both founders 2026-07-20**.
  Full evidence: [`docs/releases/V1_0_ACCEPTANCE_2026-07-20.md`](releases/V1_0_ACCEPTANCE_2026-07-20.md)
  (checklist issue #88). Every core row passed; #9 passed-with-note (in-app alert lifecycle verified,
  email deferred post-1.0 as #96/#97); optional/config-gated rows accepted-dormant.
- **Accepted production code:** `8405e8e04249387f2e9ef9d278724b49a4a071cf` (round-9) — the code running
  in production at acceptance. The declaration is documentation-only and deploys nothing. Tagged
  **`v1.0.0`**.
- **Shipped v1.0 posture:** ON — alerts, patch, winget, tools, terminal, workspace, agent_update,
  realtime; **OFF — automation (master + scheduled) and ai.** Milepost monitors and lets an operator
  act, but takes **no autonomous action** on endpoints (Phase 4 automation and Phase 9 AI ship OFF, per
  the boundary). The version-bound approval layer stays fail-closed (zero approval rows).
  **SUPERSEDED as a description of TODAY (see the automation record-correction section above):** this
  records the posture *at the v1.0 declaration on 2026-07-20* and remains accurate as history. On
  2026-07-29/30 the founder approved and enabled 6 schedules and armed both masters, so Milepost now
  does take autonomous action on endpoints. Do not quote this bullet as current.

**What v1.0 is (and is not):** v1.0 is the **single-operator MSP daily driver** — one 8 West technician
runs the MSP day on Milepost with signed agents, hardened auth, and honest telemetry. It is deliberately
**not** the full nine-phase vision: Phases 6–9 remain post-1.0, and several Phase 1–5 capabilities ship
at a founder-accepted PARTIAL scope (recorded in the capability baseline). Declaring v1.0 flipped no
kill-switch by itself and changed no boundary — it marks a founder-accepted line on the honest scoreboard,
not the roadmap's completion.

**Product-model note:** as of 2026-07-20 the founders chose the **proprietary / closed-source /
commercial-subscription** model (superseding "open-source-first") — see
[`docs/MONETIZATION_STRATEGY.md`](MONETIZATION_STRATEGY.md).

---

## PRE-v1.0 PRODUCTION MILESTONE (2026-07-18) — historical (v1.0 declared 2026-07-20)

The July 18 work was a **pre-v1.0 production milestone**, not the product-v1.0 release (v1.0 was declared
later, 2026-07-20, above). It completed the EC2 protected-deployment re-baseline, shipped three protected
deployments, delivered the Phase 5.3 UI redesign, and recorded founder acceptance of the Phase 5.1
Workspace and Phase 5.2 Live Terminal slices. Evidence:
[`docs/releases/PRE_V1_0_MILESTONE_2026_07_18.md`](releases/PRE_V1_0_MILESTONE_2026_07_18.md).

The June 29 strategic document is titled *Milepost — Product Strategy & Phased Roadmap*. Its cover's
"Version 1.0" identifies the **document version**, not a shipped product version. It defines nine broad
product phases and did not itself establish a product-v1.0 cutoff — that cutoff was set by the
founder-approved release boundary and the acceptance process completed 2026-07-20. That gate — a
founder-approved release boundary, explicit acceptance criteria, and evidence against the original
capability baseline below — was **met** via
[`docs/V1_0_RELEASE_BOUNDARY_PROPOSAL.md`](V1_0_RELEASE_BOUNDARY_PROPOSAL.md) (APPROVED, PR #93) and
[`docs/releases/V1_0_ACCEPTANCE_2026-07-20.md`](releases/V1_0_ACCEPTANCE_2026-07-20.md).

## EC2 migration COMPLETE — feature freeze LIFTED (2026-07-17); Phase 1E.2 re-baseline COMPLETE (2026-07-18)

**The HostGator → AWS EC2 production migration is complete (founder-confirmed 2026-07-17), and the EC2
migration feature freeze is LIFTED.** Production now runs on **AWS EC2 — Ubuntu 24.04 LTS, Apache, PHP 8.3.x,
MySQL 8.0.46 — at `https://support.8westit.com`**; there is no cPanel and no LiteSpeed. The EC2 data volume is
mounted beneath `/srv/8west`; MySQL and operational logs use the data-volume design established during
migration. Mission Control's read-only database connection to the EC2 MySQL service is operational.
The current EC2 application root is `/srv/8west/apps/milepost/current`; Apache serves
`/srv/8west/apps/milepost/current/public` as the DocumentRoot.

**Phase 1E.2 is COMPLETE (2026-07-18).** The protected deployment workflow was retargeted, installed, and
bootstrapped on EC2: dedicated `mpdeploy` receiver identity (forced command, pinned host key), receiver +
`receiver.conf` installed outside the app root, `milepost-production` environment repointed, first EC2 audit
fail-closed on 104 discrepancies (103 mode-only + `.user.ini`) which were reconciled by approved plan, then
`AUDIT OK` (run 29640186108) and the controlled adoption `ADOPT OK` (run 29640303064) recorded accepted
baseline `28b8d537…`. **The EC2 tree IS the accepted protected-deployment baseline**, and protected deploys
are live. At that checkpoint production was `04f5633af560602e91e826cbf2cf29fb13a2e301`, the production-closeout
record for the protected default-off SNMP health, availability-alert, interface-history, and LLDP release
described at the top of this roadmap. The earlier
`252a25d789f1ed3d5de8930b398cde1f7a8a9bfa` client-scoped setup/presentation release and
`1e29f460a1a186eb2b5ce3ff2ccdd2eb228b240b` SNMP 1.17.1 diagnostic release are historical (PR #330;
push CI `31735891008`, protected audit `31736157163`, deploy `31736218924`, post-audit `31736306375`;
no migration). The protected six-table foundation remains from
PRs #323 + #326 (CI `31673601525`, migration/deploy `31674682480`). Its immediate predecessors,
now historical, are `51fbe533dc2eb249bbc3ff87b90647a705f7e19e`, the RustDesk relay lifecycle release
(PR #324; deploy `31666208949`, post-audit `31666847978`), and
`3e2cb75d469a5388b3c96d30ab2fee052d66301b`, the automated OS and third-party patching
release (PR #322; push CI `31660990593`, deploy `31661624074`),
`e72cad03df9656903f3bb7998e8f3d914f7c9685`, the shared Westy layout release (PR #320), and
`55d6575987c6e36871aa7e82bc0709cee709331f`, the atomic tenant
lifecycle/reclaim release (PR #314; push CI `31460510241`, pre-deploy audit `31460641368`, deploy
`31460685148`, post-deploy audit `31460737023`). Earlier predecessors are
`2d6a5f7ef0c14638686166893c753f5d27428704` (tenant session/suspension plus per-tenant
cron/metrics containment; PR #313, deploy `31456249510`, post-audit `31456290491`),
`48a691a14581839ffcf05a59a83187b53c28663c` (pool-readiness prerequisite and bounded svc-dispatch
receipt; audit `31439998018`), `32dd300c38b58c0159f4e4d802932830960b9d98` (PR #311 pool
activation readiness; CI `31413859020`, audit `31414066290`, deploy `31414143523`, post-audit
`31414501776`), and `90af18f0083855728099b482da1bf34a4d679f93` (PR #308 T-SR remediation;
audit `31375061332`, deploy `31375633281`). The T-SR release closed nine cross-tenant defects and
turned the disposable drill verdict to GO; its full record remains in
[`docs/PHASE_7_TSR_DRILL_PLAN.md`](PHASE_7_TSR_DRILL_PLAN.md) §11 and the Phase 1E row below. Its
predecessor, also historical, was `dfa18d81a9ecadeeb2e160b4e4c3aa901b6e2458`, the T-7 predicate
release (PR #305; audit `31360238989`, deploy `31360347768`). The superseded
`9ad2561844d2f346a11e42b0b8decee78f106c46`, the Phase 7 T-5 tail
release — PR #294, deployed 2026-08-09 after audit `31340512195` `AUDIT OK` and deploy
`31340553098` `DEPLOY OK`; full record in the Phase 1E row. Its immediate predecessor:
`463aee10784bafb5a473b8c1c6425b2ecb2c02dd`, the Phase 7 T-5
real-time + service-channel scoping release (PR #291), deployed 2026-08-09 after audit
`31337747385` `AUDIT OK`, protected deploy `31337804458` `DEPLOY OK`, backup `20260809T214924Z`
(receipt beside it); `migration=none`, `config.php` untouched, no rollback; verified by EXECUTION —
`deploy-state/current.sha` reads the new SHA on the host, presence flowed through the NEW
claim-gated `metrics_snapshot` from the still-old RT container within seconds (4 agents online,
`last_seen_at` 8 s fresh, `agent_metric_samples` 0 s behind), the edited `agent_live.php` and two
svc endpoints answered clean 401 refusals (no 500s), and the Apache error log carried zero
`MP_SVC_TENANT_DENY`/`MP_TENANCY_REFUSED` lines and zero fatals. The RT container was redeployed
with the T-5 backend the same evening (~22:07Z, founder-executed, portal-first order held) and
proven live by the wrong-tenant presence probe reading offline — RT deployment record §0.6; the
query-signing tail then landed with PR #294 the same evening — with one measured surprise: the
container's five-file update had omitted `serviceSign.js`/`portalClient.js`, so the box still
verifies path-only and a full-`src/` rebuild (founder-run) is the open operator step; see the
Phase 1E row's current-release note. The prior accepted production
`927d3296d89c2c40dd071d5795299c2773f332ff`, the Phase 7 T-4
enrollment-scoping release (PR #289), deployed 2026-08-09 after audit `31333094533` `AUDIT OK`,
protected deploy `31333124959` `DEPLOY OK`, backup `20260809T200046Z`; the prior accepted
production `1ac0920e787d829997b940f6427028c7f4c85b1b`, the T-3 follow-up
(PR #287), deployed 2026-08-09 after audit `31331134779` `AUDIT OK`, protected deploy
`31331178720` `DEPLOY OK`, backup `20260809T191617Z`; the earlier accepted production
`a87a8384b248201c5ff36ec1b037762b9ec4193c`, the Phase 7 T-3
auth-and-claims release (PR #285), deployed 2026-08-09 after audit `31329626163` `AUDIT OK`;
protected deploy `31329849825` `DEPLOY OK`; a first deploy dispatch `31329714874` was correctly
REFUSED by the confirmation-phrase gate; receiver backup
`milepost-backup-20260809T184555Z-a87a8384b248201c5ff36ec1b037762b9ec4193c.FJQ0uX`;
`migration=none`, `config.php` untouched, no rollback; verified by EXECUTION — `/login.php` and
`/password_reset.php` HTTP 200 on the deployed code, and a deliberate failed login POST exercised
the new `login_email` resolver end-to-end against the production database, returning the clean
refusal with zero fatals); the prior accepted production
`d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36` (the Phase 7 T-2 tenancy
release, deployed 2026-08-09 after audit `31322244229` `AUDIT OK`; protected deploy `31322321050`
`DEPLOY OK` with the pinned `phase7_t2_tenancy` migration applied after a verified DB backup —
receipt `milepost-migration-receipt-20260809T155358Z-…json`, `verification: ok`; receiver backup
`milepost-backup-20260809T155406Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.b9DGQM`; `config.php`
untouched; no rollback), the earlier accepted production `85f9b274c612b55411147372a730d0988c77a556`
(audit `31291016741`, deploy `31291052428`, backup `20260809T024728Z`) and the prior deploys
`f9ce4cfa1505db9f10e91736cdfcb467f54d35b7`, `e6b4a842ba9532982fe8e7daa4ee8b9137b089ca`,
`c555093cdd36137f8ef9d17b262b0d83553422e8`, `1cc9ced618aaf5db1f867c3173250ffdbed1a4d3`,
`41fef3aee45d3ef5943f327757f8f2d5ab2281f0`, `587e14e97d33eae4796d51c4df54917a9e3a9c43`,
`fa2b6db55db9ec4dbaf53e0a6a7ab515829766c8`, `29d5f5eab28c0985318a2c033fd40ad058e09a7e`,
`8ef68744cc3091fa7a43b9a37e1afac249e65091`, `a9020ac7c93bb78ecc7e4c6316b5b103f484dd9a`,
`5fbd91c39c20895e454ced6c83a24d8a934861f0`, `530bfa55f0fc2b73fd8e66c15dddcf56f22c72ba`, `68882d837ad83ac648ce716c5201cbf117427695`, `01ea3627904ecb6453735730bf493fd246d461b6`, `e86351fc262e50be1a6a219314b76013364fc707`,
`862a0e77103ff2397e0744a625425cb02feac633`, `604f56a1970d93d8c0dfd0119a20ae2c9e016774`, `0790a7788fbe5dc0ad5250d59959e7daf61317f5`,
`8a5a4fab73d7404dd9feb50167b376aaf38877e6`,
`973bc1d799ea365b6b378101d446503bfb40e866`, `2b9a5531c8fcd0fa655ae7abc4f271409ac52ddd`,
`ec861b49e67b4f5515344a9c476dbc56156f882a`, `fef19dbf99b32fa60215db64a972e2bdd4dfb853`, `b65eeb3c8d4108cec26de850b1e662757eaa61ee`,
`9ca9124270c74e56393f093c418acd2e46db6d25`, `bd8e78f9b61084292657e928744e100226f52b69`,
`b6e665220c972ac047a3517fa3e6e188349a42b9`, `817143f559f22d627b7b7a17c6df7cdde46830b1`,
`a8e41d86ca66bd4245e31a1c77a73ffaad005a97`, `574c331a923cd3651cbce56f032dda7d35811867`,
`632aaa7c03fe1b1d2d6cfd83bd776294e2cf53f6`, `e6a08ee6f07cdb22dda5affb4a40a071443fe4c2`,
`8405e8e04249387f2e9ef9d278724b49a4a071cf` and the earlier
deploys `301ede2c3bff987d42e56bc52d73d4bda12be371`, `6af5fa78c18413ecd6eab47bd41183c874d8cb58`,
`f0fe9c72a2f92dec8fb66fdde6286e653eab1b54`, `bbe11e94e0f9eebb1ae8d3124bad2814a1f8474e`,
`0754efea83cea2ef6379ebff66767f9818508cc8`, `caf7e2690b7997ab533115a14c459364d69301a0`,
`80fd44a734af89aea342e0288ff4ce480dfb6243`, `bc6ea86676647a8b90ce5821869c77c9a028331d`,
`b0a92ef3ed6aee32b7d364f2a9d07f63b420e62e`, `d0055d78fa6ddc289d566c49fa1618efb2278c8f`,
`710f8e941fb7eaf6c17462473b5309857994b195`, and `e053b2ffad87b85533d0e98aebc948c2f91b92f6` are
historical). Evidence:
[`docs/releases/PRE_V1_0_MILESTONE_2026_07_18.md`](releases/PRE_V1_0_MILESTONE_2026_07_18.md). The
historical snapshot commit `5432d572232aef300be20e2a9beeb84886e4b08e` remains evidence-only and must
never be merged. Feature development is unblocked.

**Incident secrets — both RESOLVED 2026-07-20 (founder-authorized, Frankie), verified by evidence.**
`service_secret` was **rotated for real**: the RT host was identified (Linode `173.255.206.232`, separate from
Mission Control's `45.33.125.99`), then a portal-first hard cutover to a fresh secret was executed and
verified — portal and RT container fingerprint identically to each other and differently from the retired
exposed value, no `401`s after cutover, and live telemetry resumed (the HMAC-signed `/api/svc/*` path proves
the new secret authenticates). The production **database credential** is confirmed resolved: EC2 `mysql.user`
shows the portal account's password set fresh at cutover (`2026-07-17`, post-containment) and Mission Control's
read-only account distinct and scoped to `mc.8westit.com` (nuance recorded: the DB username retains the
historical `qygiabte_` prefix — password new, username reused). Evidence:
[`docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md`](security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md)
§6. All automation gates were Off / fail-closed and `automation_approval_decisions` had **zero rows** at that
verified stopping point. **Overtaken on 2026-07-29/30** — both masters are armed and 19 approval decisions
exist; see the automation record-correction section near the top of this document.

> **🧊 Historical evidence — the EC2-migration feature freeze this supersedes (declared 2026-07-17, now
> LIFTED).** Milepost was frozen at the EC2 migration stopping point: no Script Library v1 or new product
> increment; no schema, agent, or installer change; no automation activation; and no deployment except an
> emergency security fix approved by Mary and Frankie. That freeze is preserved here as **dated history** and
> **no longer governs** — the migration it was waiting on is complete. It is recorded, not active.

See [`docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md`](PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md),
[`docs/deployment/EC2_MIGRATION_INVENTORY.md`](deployment/EC2_MIGRATION_INVENTORY.md), and
[`docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md`](security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md).

---

## Phase status (authoritative)

| Phase | Title | Status |
|---|---|---|
| Real-Time Foundation & Core Hardening | (see official status wording below) | in progress — verification/consolidation ongoing |
| 1B | CI baseline | implemented (CI green on `main`) |
| 1C | Authenticode readiness | implemented; production signing **PROVEN 2026-07-19** — first signed release: `sign-release.yml` run `29684322892` (SHA `b68e338d…`) signed `EightWestAgent.exe` + both template MSIs under `CN=8 West Ventures, LLC` (thumbprint `9E9889775CCA07335FD542B60FBBFA69EC329EC3`), RFC 3161 timestamped, independently verified (`SIGN RELEASE OK`; receipts + immutable-artifact evidence in the run's workflow artifact, founder-downloaded). **Production now serves those SIGNED templates** — the `installer_delivery.mode` flip went LIVE later the same day (see the 1D row and the Production Authenticode section). **Current gate posture (founder ruling 2026-08-10): OPEN client-by-client only; every named client still requires Frankie's explicit approval, and signing never authorizes rollout by itself.** |
| 1D | Immutable enrollment delivery | **LIVE IN PRODUCTION (flipped 2026-07-19, Mary + Frankie approved).** Signed templates + `immutable-artifact-evidence.json` + `signing-manifest.json` hand-placed in the trusted installers directory (unsigned templates parked as `.bak-unsigned` rollback copies); `config.php` set to `mode='immutable'`, `require_authenticode=true`, publisher `8 West Ventures, LLC`, thumbprint-pinned. **Verified end-to-end the same day** by a fresh founder-laptop dogfood enrollment: bootstrap `.cmd` → ticket → verbatim signed MSI → Authenticode `Valid / CN=8 West Ventures, LLC` on the installed service binary → real (non-placeholder) enrollment key → device online in the portal. `legacy` remains the code default and rollback path. Shakeout findings for the backlog: the bootstrap needs an explicit non-admin early-fail (a non-elevated run dies as bare msiexec 1603), and the MSI package should be marked x64 (installs to `Program Files (x86)` — longstanding cosmetic quirk). |
| **1E** | **Protected GitHub production deployment** | **implemented, configured, and previously in controlled production use on HostGator (historical).** First controlled bootstrap: run `29347326080`, SHA `596a2906447de0b465c7e665d7930adce124a591` (historical); prior accepted production `f89a31e944fc1a3a58f3990fbef3f2d3da68875b` (historical). prior accepted production `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` and `8888f50278d4a34349461f98b6064630d430965f` (both **historical**). The EC2 adoption baseline `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15` and the July 18 EC2 deploys `e053b2ffad87b85533d0e98aebc948c2f91b92f6`, `710f8e941fb7eaf6c17462473b5309857994b195`, `d0055d78fa6ddc289d566c49fa1618efb2278c8f` (all **historical**). The Phase 1.6.2 release `b0a92ef3ed6aee32b7d364f2a9d07f63b420e62e` (PR #41; audit `29668745094`, deploy `29669043091`, 2026-07-19; shipped PRs #34–#41) is now **historical**. The velocity-sprint batch `bc6ea86676647a8b90ce5821869c77c9a028331d` (PRs #43–#48; audit `29670670450`, deploy `29670761906`, 2026-07-19) is now **historical**. The round-2 batch `80fd44a734af89aea342e0288ff4ce480dfb6243` (PRs #50–#51; audit `29671978944`, deploy `29672207085`), the round-3 batch `caf7e2690b7997ab533115a14c459364d69301a0` (PRs #53–#55; audit `29672962497`, deploy `29673257557`), and the round-4 batch `0754efea83cea2ef6379ebff66767f9818508cc8` (PRs #57–#59; audit `29674381322`, deploy `29674442850`) are now **historical**. The round-5 batch `bbe11e94e0f9eebb1ae8d3124bad2814a1f8474e` (PRs #61–#62; audit `29674923922`, deploy `29675015671`), the round-6 batch `f0fe9c72a2f92dec8fb66fdde6286e653eab1b54` (PRs #69/#71/#72; audit `29682917232`, deploy `29682970968`), and the round-7 batch `6af5fa78c18413ecd6eab47bd41183c874d8cb58` (PR #77; audit `29684988732`, deploy `29685039640`) are now **historical**, as is the round-8 release `301ede2c3bff987d42e56bc52d73d4bda12be371` (PR #81 — Phase 2.3 slices 2–3, both DEFAULT-OFF; audit `29707954742`, deploy `29707979369`). The round-9 release `8405e8e04249387f2e9ef9d278724b49a4a071cf` (PR #83 — Phase 2.4 slice 3, acknowledge from the NOC board via the existing reviewed `alerts_action.php`, plus the v1.0-proposal row refresh; audit `29710507296`, deploy `29712705909`, 2026-07-20; also the v1.0-acceptance production code) is now **historical**. The round-10 release `e6a08ee6f07cdb22dda5affb4a40a071443fe4c2` (PR #101 + PR #100; 2026-07-21) and the round-11 release `632aaa7c03fe1b1d2d6cfd83bd776294e2cf53f6` (PR #103 — typed self-diagnosing catalog-import errors, sticky import bar, UX-sweep backlog; audit `29795855282`, deploy `29796076963`, 2026-07-21) are now **historical**. The round-12 release `574c331a923cd3651cbce56f032dda7d35811867` (round-12; audit run `29799770056` `AUDIT OK`, protected deployment run `29799804879` `DEPLOY OK`, 2026-07-21; ships PR #107 — multi-provider AI Automation Assistant: per-request Claude / ChatGPT / Grok → model → effort selection validated server-side, three providers behind one dispatch, editable generated scripts — shipped **dark behind the DEFAULT-OFF `ai.enabled` gate** (no provider is contacted until a founder enables it and adds a key); `config.php` untouched, no migration, no rollback). **Separately the same day, the 2026-07-04 script-metadata migration (`portal/db/migrations/2026-07-04_phase4_ai_scripting.sql`, additive columns + backfill) was applied to the production database — founder-authorized and founder-executed (Frankie) via SSH after a verified full backup (`deploy-state/backups/db-migration-2026-07-04-ai-scripting-20260721T022340Z`, full dump 31 tables + scripts-table dump + SHA256SUMS), then schema- and backfill-verified read-only.** This was an explicit founder decision under the post-v1.0 Frankie-only governance, outside the pinned protected-migration workflow (which still knows only `phase4a4_approval_table`); the root cause it fixed: production's `scripts` table predated the 2026-07-04 columns, so the catalog import's first INSERT failed. First real import then succeeded (18 scripts; risk/review/provenance verified in the DB). Round-12 is now **historical**, as is the round-13 release `a8e41d86ca66bd4245e31a1c77a73ffaad005a97` (PR #116 — hosted macOS one-liner installer, DEFAULT-OFF `mac_agent`; audit `29818000583` `AUDIT OK`, deploy `29818629122` `DEPLOY OK`, 2026-07-21). The round-14 release `817143f559f22d627b7b7a17c6df7cdde46830b1` (PR #117 — macOS double-enroll fix, `-once` before daemon start, guard-pinned; protected deployment run `29822213134` `DEPLOY OK`, 2026-07-21; same-day founder-executed operational changes recorded in the header note: Mac agent binaries staged in `installers/mac/`, `mac_agent.enabled` flipped ON) is now **historical**, as is the round-15 release `b6e665220c972ac047a3517fa3e6e188349a42b9` (PR #126 — UX sweep: resizable sidebar, script-library List/Details/Grid views, AI-picker restyle, shared sticky action bars; presentation-only, `MP_ASSET_VER` → `20260721a`; deploy `29874695917` `DEPLOY OK`, 2026-07-21). The round-16 release `bd8e78f9b61084292657e928744e100226f52b69` (PR #128 — outbound-email verify path: admin-only `email_test.php` + Microsoft 365 SMTP recipe; founder-dispatched deploy `29877646122` `DEPLOY OK`, 2026-07-21, after the fail-closed gate correctly REFUSED a truncated-SHA dispatch `29877328570`) and the round-17 release `9ca9124270c74e56393f093c418acd2e46db6d25` (PR #130 — mailer errors carry the SMTP server's full response text; founder-dispatched deploy `29883791263` `DEPLOY OK`, 2026-07-22 — the improvement that surfaced the Entra security-defaults block) are now **historical**. The round-18 release `b65eeb3c8d4108cec26de850b1e662757eaa61ee` (PR #131 — Microsoft Graph mail delivery, OAuth app-only, preferred transport with SMTP fallback; founder-dispatched deploy `29884567878` `DEPLOY OK`, 2026-07-22; outbound email then VERIFIED WORKING via founder-executed `alerts.graph` config + `/email_test.php`) is now **historical**. The round-19 release `fef19dbf99b32fa60215db64a972e2bdd4dfb853` (PRs #133 + #134 + #135 — 72-hour offline-alert window, Mac-only device dashboard with server-side POST refusal, and the self-service forgot-password flow; founder-dispatched deploy `29886689009` `DEPLOY OK`, 2026-07-22 — a duplicate dispatch `29886813115` was then correctly REFUSED by the state gate; `config.php` untouched by the workflow, no workflow migration, no rollback; `2026-07-22_user_email.sql` applied founder-executed after a users-table backup and the reset flow verified end-to-end) is now **historical**. The round-20 batch `ec861b49e67b4f5515344a9c476dbc56156f882a` (PRs #137–#141 — the security-hardening batch (self-update trust anchor, RBAC, headers, svc query-signing), LAN discovery + Wake-on-LAN (agent 1.7.0), the WoL device-page follow-up, LAN push-deploy (agent 1.8.0), and the sticky canary-opt-in incident fix; founder-dispatched protected deploys `29915320558`, `29925366553`, `29936650352`, `29942402897`, `29944156779` — all `DEPLOY OK`, 2026-07-22, each after a read-only `AUDIT OK` (`29915244801`, `29925078807`, `29936519899`, `29942337462`, `29944105590`); `config.php` untouched by the workflow, no workflow migration, no rollback). **Separately the same day, founder-executed via SSH after mysqldump backups of the jobs table: the `2026-07-23_lan_discovery.sql` and `2026-07-23_lan_deploy.sql` additive migrations were applied to the production database and verified** (ENUMs + both new tables present); the 1.7.0 and 1.8.0 template MSIs were hand-placed in the trusted installers directory and SHA-256-verified byte-identical; `config.php` was edited by staged, lint-checked scripts (agent_update targets + `expected_sha256` release pins, `lan_discovery.enabled=true`, `lan_deploy` block added OFF); and the four stale per-device canary flags behind the sticky-opt-in incident were cleared (all satisfied; zero devices remain opted in). The round-20 batch and the two 2026-07-22 evening releases `2b9a5531c8fcd0fa655ae7abc4f271409ac52ddd` (PRs #142 + #144 — 8 West ID SSO + config fix) and `973bc1d799ea365b6b378101d446503bfb40e866` (PR #145 — suite settings sync) are now **historical**. The Phase 4A.7–4A.9 release `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (PR #146 — approval coverage roll-up, assistant activation bound to the version-bound approval gate, computed production readiness; founder-dispatched protected deploy 2026-07-27, receiver backup `20260728T015051Z`; the pinned Phase 4A.8 migration `phase4a8_assistant_enum` applied by the protected migration path — receipt `20260728T015047Z`, verification `ok`, full DB backup first, applied artifact byte-identical to the repository-pinned checksum; `config.php` untouched by the workflow, no rollback) is now **historical**, as are the 2026-08-02 suite-SSO full-tree release `0790a7788fbe5dc0ad5250d59959e7daf61317f5` (run `30768137552`, backup `20260802T213332Z`; **reconstructed migration record, founder-authorized 2026-08-09:** the `2026-08-02_user_suite_subject.sql` migration this release depends on — `users.suite_subject` + `uq_users_suite_subject` — was applied to the production database OUTSIDE the pinned protected-migration mechanism, in the ad-hoc-SSH pattern of that period, and no backup or receipt was written at the time; the column and unique index were VERIFIED live during the 2026-08-09 T-2 pre-migration schema reads, every SSO login since 2026-08-02 has exercised them, and this sentence is the honest backfilled record of that gap rather than a claim the receipt exists) and the 2026-08-05 6.1b b1-chain release `604f56a1970d93d8c0dfd0119a20ae2c9e016774` (audit `30989320194` `AUDIT OK`; deploy `30989450823` `DEPLOY OK`; backup `20260805T083306Z`). The 2026-08-05 6.1b b4 fix-slice release `862a0e77103ff2397e0744a625425cb02feac633` (PRs #229 + #230; audit `31030608269` `AUDIT OK`, deploy `31030801182` `DEPLOY OK`, receiver backup `20260805T173702Z`; `migration=none`, `config.php` untouched, no rollback) is now **historical**. The F6 release `e86351fc262e50be1a6a219314b76013364fc707` (PR #236 — agent self-update runs on battery + the `agent_update_stalled` metric's portal surface; audit `31066599055` `AUDIT OK`, deploy `31067445517` `DEPLOY OK`, 2026-08-06, receiver backup `20260806T030550Z`) and the 6.2 slice-a surface release `01ea3627904ecb6453735730bf493fd246d461b6` (2026-08-06 — **carried the `cfg()`-arity fatal; superseded within minutes, see the incident note in the header**) are now **historical**. The `cfg()`-arity hotfix `68882d837ad83ac648ce716c5201cbf117427695` (PR #241) is now **historical**. The 6.3b release `530bfa55f0fc2b73fd8e66c15dddcf56f22c72ba` is now **historical**. **Historical accepted production SHA `90af18f0083855728099b482da1bf34a4d679f93`** (PR #308 — the Phase 7 **T-SR remediation** release, 2026-08-10T09:40Z: audit `31375061332` `AUDIT OK` — it reported `state matches expected_current (dfa18d81…)` and `live deployable tree matches expected_current baseline`, with `config.php … untouched=true`; protected deploy `31375633281` `DEPLOY OK`, `migration=none`, `config.php` untouched, no rollback, receiver backup `milepost-backup-20260810T094006Z-90af18f…L6LKCT` with its `deploy-receipt.json`, archive checksum `5087d992…` verified receiver-side, `PHP-runtime bounce OK`. It closes **nine** cross-tenant defects across two remediation rounds and turns the T-SR drill verdict from NO-GO to **GO** (record: [`docs/PHASE_7_TSR_DRILL_PLAN.md`](PHASE_7_TSR_DRILL_PLAN.md) §11). **Verified by EXECUTION, not by `DEPLOY OK`:** every changed page fetched on the live host answered its auth gate rather than a fatal — ten pages **302** to login, `alerts_action.php` **401**, `api/svc/verify_agent.php` **401**, `login.php` **200** — ruling out the undefined-function/require-chain 500 that `php -l` cannot catch.) Its immediate predecessor, now **historical**: `dfa18d81a9ecadeeb2e160b4e4c3aa901b6e2458` (PR #305 — the Phase 7 **T-7 explicit-tenant-predicate** release, 2026-08-10T05:59Z: audit `31360238989` `AUDIT OK` (live tree matched the expected baseline, no drift); protected deploy `31360347768` `DEPLOY OK`, 57 files changed / 0 deleted against a 173-file baseline, `migration=none`, `config.php` untouched, backup + receipt `milepost-backup-20260810T055953Z-dfa18d81…`, no rollback. A first deploy attempt (`31360290270`) was **refused by the workflow's own gate** for a missing confirmation phrase — fail-closed working as designed, nothing touched. **VERIFIED BY EXECUTION, not by the workflow's exit code**: (a) a read-only probe ran the deployed code with a bound tenant — `alerts_open_count`, `alerts_list`, `scripts_list`, `schedules_list`, `automations_list`, the `tool_actions` catalogue, the device-ownership gate, and `client_dashboard_find_client` all returned real rows, and the seam still REFUSED both an unpredicated scoped statement and a no-tenant statement on the live connection; (b) a DIFFERENTIAL check compared every changed read against its pre-T-7 unscoped form **at the same instant** — **11 of 11 byte-identical, 0 divergent** (dashboard grid 7, status poller 7, alerts list 3, nav badge, scripts 24, schedules 9, automations 1, tool_actions 2, enrollment keys 43 incl. the client-less orphan, ownership gate 7, NOC rollup 78), which is the founder's byte-identical requirement proven rather than assumed; (c) all seven cron logs plus the Apache log show **zero** `MP_TENANCY_*` refusals, fatals or undefined-function errors, with `isolation-watch`, `script-dispatch` and `automation-run` all executing cleanly at 06:00:01Z — after the 05:59:53Z deploy; (d) eleven changed endpoints answered 302/401, no 500s. Production measured the same day: ONE tenant, every scoped row `tenant_id=1`, **zero client-less agents**, and both `tool_actions` rows NULL-tenant built-ins. Its immediate predecessor, now **historical**: `1e070757b4e4919c084bbd7ec7f160469f0bd6c2` (PR #302 — the Phase 7 endgame **Slice C / T-6 tenant-lifecycle** release, 2026-08-10T02:02Z: audit `31348605753` `AUDIT OK` (including the plan-only migration audit — payload pin-verified, no DB connection); protected deploy `31348652834` `DEPLOY OK` **with the pinned `phase7_t6_tenant_settings` migration applied by the protected mechanism** — its SIXTH catalog entry — after a verified logical DB backup `milepost-dbbackup-20260810T020159Z-1e070757b4e4919c084bbd7ec7f160469f0bd6c2.sql` (31,419,225 bytes, SHA-256 `f9a4ff9541e1ab1c44a85364c0df122fedd089346343518739663b892bd861d1`); `MIGRATION APPLIED` with the applier's `schema_ok` acceptance (exact table shape incl. the house seed row); migration receipt `milepost-migration-receipt-20260810T020159Z-…json` `verification: ok`; receiver backup `milepost-backup-20260810T020204Z-…e4oijd` with `deploy-receipt.json`; server-side tooling (migration_lib.sh, remote_migrate.sh, confirm_migration.sh + the NEW T-6 applier) installed to `/srv/8west/apps/milepost/deploy/` immediately beforehand with replaced files in `.bak-20260810`, every install SHA-256-verified byte-identical to the merged repository; `config.php` untouched; no rollback. Ships T-6: `tenants.php` (admin-only lifecycle — create/rename/suspend/reactivate/close-with-RESTRICT, house-tenant protections, per-tenant alert-recipients editor, all audited; **not billing**, deliberately deferred), the pinned suspension closed-list (`tests/repo/tenancy_suspension.test.js`: login T-3 + enrollment T-4 + cron Slice B + NEW svc-write-door and heartbeat refusals that are POOL-MODE-ONLY — the plan's flagged founder question decided lean, refuse-in-pool/tolerate-in-single, recorded for Frank's review in [`PHASE_7_T6_TENANT_LIFECYCLE.md`](PHASE_7_T6_TENANT_LIFECYCLE.md) §2), and the `tenant_settings` storage the Slice B recipients reader was already waiting on. **Verified by EXECUTION on the deployed code:** `deploy-state/current.sha` reads the new SHA; `tenant_settings` live with exactly the house seed row (tenant 1, NULL); `mp_alert_recipients()` executed against the production DB — tenant 1 config-sourced (byte-identical), tenant 2 in-app-only reading the NEW table; `/tenants.php` answers 302→login (file live behind the admin gate) and `/login.php` HTTP 200; the cron drivers ran clean post-deploy; zero tenancy refusals, zero fatals. `tenancy.mode` remains `single`; the wider-rollout gate untouched.) Superseded: `76eaaac5ebf496c712711fe0a088570ee5e6c291` (PR #301 — the Slice B hotfix, 2026-08-10T01:40Z: audit `31347681854` `AUDIT OK`; protected deploy `31347713629` `DEPLOY OK`; receiver backup `milepost-backup-20260810T014058Z-76eaaac5ebf496c712711fe0a088570ee5e6c291.VjSnC4` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. Two tolerant `require_once tenancy.php` lines for `automation_run.php` and `script_dispatch.php`, whose require chains (`automation.php`/`scripts.php` → `bootstrap.php`) never load the seam — the Slice B per-tenant loop died on `mp_active_tenants()` undefined on those two drivers' first post-deploy tick. **Honest outage record:** from the Slice B deploy (01:29:47Z) to this hotfix (01:40:58Z) — ≈11 minutes — event automation and scheduled dispatch failed CLOSED every tick (`internal_error=1`; no dispatch at all, never wrong-tenant work; the other four drivers were unaffected). Caught within one cron tick by the deploy's execution verification, not by CI — the hermetic containment fixture's unreachable-DB config stops execution at the connect, masking the undefined function. **Verified by EXECUTION post-hotfix:** all six drivers ran clean against production data with outputs byte-shape-identical to the pre-B baselines, and `script_dispatch` immediately dispatched the delayed catch-up tick THROUGH the per-tenant loop — `fired=1`, traced end-to-end: job 1164 ← schedule 2 → agent 4, `device_tenant=1`, claimed and `done` by the agent within the minute. Zero `MP_TENANCY_REFUSED`, zero fatals, login HTTP 200 in 0.067s.) Superseded: `761ec64fc40d8726285197bc83c08410fbd8cc30` (PR #300 — the Phase 7 endgame **Slice B** release, 2026-08-10T01:29Z: audit `31347177216` `AUDIT OK`; protected deploy `31347216260` `DEPLOY OK`; receiver backup `milepost-backup-20260810T012946Z-761ec64fc40d8726285197bc83c08410fbd8cc30.nsYUuC`; `migration=none`, `config.php` untouched, no rollback. **The tenancy seam ledger CLOSED at 0 files / 0 raw scoped calls** — the cron per-tenant loop landed: six drivers iterate `mp_active_tenants()` inside `tenant_scope()` with tenant-bounded driving reads, the five per-request caches are keyed by (effective tenant, agent), recipients resolve per tenant through `mp_alert_recipients()` (house tenant = config, byte-identical), suspension semantics pinned (a non-active tenant gets NO cron work), and the `global`-scope automation/schedule/rollout hazard is closed structurally. Record: [`docs/PHASE_7_SLICE_B_CRON_TENANT_LOOP.md`](PHASE_7_SLICE_B_CRON_TENANT_LOOP.md). Its ~11-minute automation_run/script_dispatch failure and the fix are recorded at the hotfix entry above.) Superseded: `1d0e63ed76a1561996080f58d28ed7045463e334` (PR #299 — the Phase 7 endgame Slice A release, 2026-08-10T01:08Z: audit `31346253677` `AUDIT OK` (live tree matched the `9ad2561…` baseline, no drift); protected deploy `31346302057` `DEPLOY OK`; receiver backup `milepost-backup-20260810T010859Z-1d0e63ed76a1561996080f58d28ed7045463e334.sAqSXT` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. A first audit dispatch `31346112264` was correctly REFUSED by the exact-SHA gate — the operator passed a hand-typed SHA whose tail did not match the real main tip; fail-closed, nothing touched, re-dispatched with the `rev-parse` value. Ships the svc_auth strictness change: `require_service()` no longer tolerates the retired path-only HMAC base for query-carrying requests — the portal verifier is now exactly as strict as the RT backend's (whose fallback was removed in the T-5 tail and whose full-`src/` rebuild is M18-verified). Also corrects the stale "deferred LAN fixes" premise in NEXT.md and the endgame plan (both fixes landed 2026-08-08 in `57f94dd`/`d9b6377`). **Verified by EXECUTION on the deployed code** (server-side signed probes, secret never printed): a query-carrying svc POST signed over the retired path-only base now answers `401 Bad signature`, while the same request signed over the query-aware base passes the signature and replay layers and fails only on payload validation (`400 agent_id and job_id required`); `deploy-state/current.sha` reads the new SHA; the application-log sweep found zero `Bad signature` entries from live traffic, zero tenancy refusals, zero fatals; `/login.php` HTTP 200 in 0.047s; the every-minute alert cron ticked normally on the deployed tree at 01:11Z.) Superseded: `9ad2561844d2f346a11e42b0b8decee78f106c46` (PR #294 — the Phase 7 T-5 tail release, 2026-08-09: audit `31340512195` `AUDIT OK`; protected deploy `31340553098` `DEPLOY OK`; receiver backup `milepost-backup-20260809T225436Z-9ad2561844d2f346a11e42b0b8decee78f106c46.iOimj9` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. Ships (1) the query-signing tail — `rt_call()` signs the query-aware base (`path?query`) so `/internal/presence`'s `agent_ids` and `tenant_id` ride inside the HMAC, and `serviceSign.js` verifies ONLY that base (transitional path-only fallback removed) — and (2) the founder-decided retirement of the two caller-less svc endpoints `job_create.php` and `agent_policy.php` (T-5 doc §8 Q1; `tenancy_svc_claims.test.js` pins their absence; the four live endpoints kept their gates byte-identical). Verified by EXECUTION on the deployed code: `deploy-state/current.sha` reads the new SHA; the retired endpoints answer 404 while `job_result.php` stays 405-alive; `/healthz` through `rt_call()` returns `ok` with 4 connections. **Execution testing also FALSIFIED a premise of this slice:** the production RT container does NOT verify query-aware signatures — a signed probe showed it 401s the query-aware base and accepts path-only, because the 2026-08-09 §0.6 five-file scp omitted `serviceSign.js`/`portalClient.js` (changed by the never-shipped-to-box `4bb1579`). Until the founder's full-`src/` scp + compose rebuild lands, query-carrying presence GETs fail signature and the portal degrades exactly as designed — live tiles fall back to the MySQL snapshot, `rt_agent_online()` reads conservative-offline (fail-closed for destructive-action gating), and RT job dispatch (a query-less POST) is unaffected. The rebuild block was handed to the founder the same evening. **CLOSED 2026-08-09 ~23:51Z:** the full-`src/` rebuild ran (founder-authorized, assistant-executed) and was verified by execution — correct query-aware signature 200, retired path-only signature 401, tampered query 401, right/wrong-tenant presence asymmetry intact, both Docker networks re-attached, 4 agents back in 3 s, zero errors either side; evidence in the RT deployment record M18. The presence-degradation interim is over: `agent_ids` + `tenant_id` are HMAC-protected end-to-end.) Superseded: `463aee10784bafb5a473b8c1c6425b2ecb2c02dd` (PR #291 — the Phase 7 T-5 real-time + service-channel scoping release, 2026-08-09: audit `31337747385` `AUDIT OK`; deploy `31337804458` `DEPLOY OK`; backup `20260809T214924Z`; details in the 1E.2 section note and the T-5 record doc). Superseded: `927d3296d89c2c40dd071d5795299c2773f332ff` (PR #289 — the Phase 7 T-4 enrollment + installer scoping release, 2026-08-09: audit `31333094533` `AUDIT OK`; protected deploy `31333124959` `DEPLOY OK`; receiver backup `milepost-backup-20260809T200046Z-927d3296d89c2c40dd071d5795299c2773f332ff.HlY84h` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. An enrolling device's tenant now derives key → client → tenant through the two new pinned resolvers; enrollment refuses client-less keys, unresolvable/non-active tenants, and cross-tenant re-enrolls with audited reasons behind a generic outward response; the agents INSERT is tenant-stamped and every enrollment write runs bound; key creation requires a client; both installer pages joined the closed world (seam ledger 11 files / 56 calls). Verified by EXECUTION on the deployed code: the legacy download lookup with an unknown 64-hex key ran the `enrollment_key` resolver end-to-end against the production database (generic 404), a deliberate enrollment attempt with an unknown key returned the correct JSON refusal (403, `Enrollment key not recognized`), and login stayed 200. Operator follow-up open: the ONE client-less production key (of 42) is refused at enrollment until assigned or retired — it renders "no client — enrollment refused" on the key list. `tenancy.mode` remains `single`; signed templates stay shared.) Superseded: `1ac0920e787d829997b940f6427028c7f4c85b1b` (PR #287 — the T-3 follow-up, 2026-08-09: audit `31331134779` `AUDIT OK`; protected deploy `31331178720` `DEPLOY OK`; receiver backup `milepost-backup-20260809T191617Z-1ac0920e787d829997b940f6427028c7f4c85b1b.4CETr1` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. One deployable-file change — `script_save()`'s INSERT now stamps `tenant_id` via `tenant_require()` after the founder retired the 4A.4 freeze-of-the-freeze assertion that had structurally blocked the reviewed re-pin (T-3 record doc §5); the write-guard ledger closes at its floor, 2 files / 2 INSERTs, both lineage-blocked. Also records four founder rulings of 2026-08-09: the wider-rollout gate's opening condition (CLOSED until T-SR passes, then client-by-client founder-approved expansion; D8 deferred), the reconstructed `users.suite_subject` migration record (below, at the 2026-08-02 release), the `vuln`/`compliance` kill-switches confirmed staying ON, and the already-retired `phase4_readiness_audit` guard bullet cleared. Verified: login 200 and the session gate redirecting correctly on the deployed tree; the stamped create-branch is admin-session-only and follows the identical pattern already proven live in seventeen sibling sites since the T-3 deploy.) Superseded: `a87a8384b248201c5ff36ec1b037762b9ec4193c` (PR #285 — the Phase 7 T-3 auth-and-claims release, 2026-08-09: audit `31329626163` `AUDIT OK`; protected deploy `31329849825` `DEPLOY OK`; a first deploy dispatch `31329714874` was correctly REFUSED by the confirmation-phrase gate (fail-closed, nothing touched); receiver backup `milepost-backup-20260809T184555Z-a87a8384b248201c5ff36ec1b037762b9ec4193c.FJQ0uX` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. Ships the `8west:tenant` claim resolution with its seven-reason fail-closed deny vocabulary, the pinned resolver registry (`tenant_resolve_by`), tenant-stamped SSO provisioning, the 18 blocker-1 re-throws, and the ledger pay-down (seam 13 files/60 calls; writes 3 files/3 INSERTs). Verified by EXECUTION on the deployed code: `/login.php` and `/password_reset.php` HTTP 200, and a deliberate failed login POST ran the new `login_email` resolver end-to-end against the production database — clean refusal, zero fatals, zero tenancy refusals. The live 8 West ID issuer was independently confirmed the same day (no changes made): every minted token carries `8west:tenant` = `8west` (string, signature-verified, token fingerprint prefix `211eed8b58443af5`), Milepost's registry row is `slug=8west, name=8 West IT, status=active` — an exact match — and the producer rules (lowercase, never renamed, never recycled, `8west`/`internal` never customer-assigned) hold on the live producer. `tenancy.mode` remains `single`.) Superseded: `d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36` (PRs #282 + #283 — the Phase 7 T-2 tenancy release, 2026-08-09: audit `31322244229` `AUDIT OK`; deploy `31322321050` `DEPLOY OK` **with the pinned `phase7_t2_tenancy` migration applied by the protected mechanism** — its fifth catalog entry, the first migration since 4A.8 to ship through the pinned path rather than a founder SSH session — after a verified logical DB backup `milepost-dbbackup-20260809T155358Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.sql` (29,932,682 bytes, SHA-256 `e91766643eddae778a158c2e5b49dd96f60119e0294704c599f1c52db9271c41`); `MIGRATION APPLIED` with the applier's full sixteen-table `schema_ok` acceptance; migration receipt `milepost-migration-receipt-20260809T155358Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.json` `verification: ok`; receiver backup `milepost-backup-20260809T155406Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.b9DGQM`; server-side tooling founder-installed to `/srv/8west/apps/milepost/deploy/` immediately beforehand with replaced files in `.bak-20260809` and every install SHA-256-verified byte-identical to the repository; `config.php` unchanged; no rollback; verified by execution — `/login.php` HTTP 200 in 0.16s ON the new schema, the request path that reads the brand-new `users.tenant_id` through `tenant_resolve()`, with zero fatals and zero tenancy refusals in the application log). Superseded: `85f9b274c612b55411147372a730d0988c77a556` (PR #280 — strict shared installer-evidence validation and confirmed-success-only Wake-on-LAN verdicts; audit `31291016741` `AUDIT OK`, deploy `31291052428` `DEPLOY OK`, post-deploy audit `31291093047` `AUDIT OK`; exactly three deployable files changed; backup `milepost-backup-20260809T024728Z-85f9b274c612b55411147372a730d0988c77a556.sWD3Rm`; `migration=none`, `config.php` unchanged, no rollback; public login HTTP 200 and logout finished HTTP 200 at the central 8 West ID login). Superseded: `f9ce4cfa1505db9f10e91736cdfcb467f54d35b7` (email-login and corrected migration ordering), `e6b4a842ba9532982fe8e7daa4ee8b9137b089ca` (PR #278 first installer/WoL audit slice), and `c555093cdd36137f8ef9d17b262b0d83553422e8` (PR #277 tenancy binding). **Six 2026-08-08 deploys — PRs #268/#270/#271/#272/#274/#276 — went unrecorded while they happened, leaving this constant five releases behind the running server for the second time in one day.** **THE FIVE UNRECORDED 2026-08-08 DEPLOYS, entered retroactively 2026-08-09** — each ran the full audit-then-deploy gate and each was verified by execution at the time; only the written record was skipped. `99f317f3096e2fff061b897c5a403f09d564ffae` (PR #270 — the tenancy scoping seam, T-1 stage 1: one gate, a closed-world guard, fail-closed on absence). `d7d564c4e33e931adaffac8e55ee2d3b9e1ec0f2` (PR #271 — the guard's two blind spots repaired, plus tenancy batch 1: ten session-authed pages). `66d42c6bf6c4a5d88cab4196d8fbcc54109c4aca` (PR #272 — `tenant_prepare()` and batch 2: six more pages). `ae9a5c78c7d6b4b5b21fd7b5aff712130e1953f0` (PR #274 — three stale slice guards retired by founder decision, plus batch 3: nine pages including `agent_timeline.php`, which the retired freeze had made unmigrable). `43f20abb89f82dad0aca3d75d6262669419df8f3` (PR #276 — the two LAN fixes, the pre-flight installer drift check, and the automation findings). Superseded detail: `4d56a5944b0ea78e71914ce6e80aff0c425b907b` (PR #268 — central 8 West ID logout; read-only audit `31276310455` `AUDIT OK`, protected deploy `31276354147` `DEPLOY OK`, backup `milepost-backup-20260808T201316Z-4d56a5944b0ea78e71914ce6e80aff0c425b907b.SSHssB`, receipt `deploy-receipt.json`, `migration=none`, `config.php` unchanged, no rollback; public `/logout.php` ended at `https://id.8westit.com/login.php` with HTTP 200). **Those tenancy and Westy changes are now DEPLOYED — PRs #270, #271, #272, #274, #276 and #277 all reached production between 2026-08-08 and 2026-08-09; this row no longer describes them as merged-but-not-live.** Superseded detail: `1cc9ced618aaf5db1f867c3173250ffdbed1a4d3` (PR #264 — Wake-on-LAN targets and senders resolve from LAN discovery when `agents.local_ip` is blank; both LAN suites repaired and wired into CI after being found orphaned, one of them fatal partway through. Audit `31263172477` `AUDIT OK` then `DEPLOY OK` 2026-08-08T14:57Z, run `31263231821`, receiver backup `20260808T145742Z`; `migration=none`, `config.php` untouched, no rollback; verified by EXECUTING the deployed resolver against production data). Superseded detail: `41fef3aee45d3ef5943f327757f8f2d5ab2281f0` (PR #263 — suite-wide MFA authentication evidence; runs `31253849934` / `31253876204`, 2026-08-08T10:56Z; **live but unrecorded until 2026-08-08**). Superseded detail: `587e14e97d33eae4796d51c4df54917a9e3a9c43` (PR #258 — the device page no longer scrolls itself down while a job runs (`showOutput()` scrolled on every poll tick and on the page-load auto-resume; scrolling is now opt-in per call site and pinned by a guard), and the Westy chat survives navigation via bounded per-tab `sessionStorage` keyed by user id, with approvable draft cards deliberately NOT restored. Audit `31248563927` `AUDIT OK` then `DEPLOY OK` 2026-08-08T08:32Z, protected deployment run `31248590067`, receiver backup `20260808T083202Z`; `migration=none`, `config.php` untouched, no rollback). Superseded detail: `fa2b6db55db9ec4dbaf53e0a6a7ab515829766c8` (PRs #259 + #260 — the Westy restoration: the chat reply schema shrunk back under the provider's compiled-grammar limit, which had been refusing EVERY chat outright with "The compiled grammar is too large" long enough that the drafting path may never have worked in production; plus real failure-reason logging on `assistant_chat.php` and `installer_manifest.php`, since the discarded provider sentence was what made the outage expensive to diagnose. Audit `31245259593` `AUDIT OK` — live tree matched the expected baseline, no drift — then `DEPLOY OK` 2026-08-08T07:03Z, protected deployment run `31245305521`, receiver backup `20260808T070342Z`; `migration=none`, `config.php` untouched, no rollback). Superseded detail: `29d5f5eab28c0985318a2c033fd40ad058e09a7e` (PR #257 — the avatar the CSP blocked, which rendered as a broken image; `DEPLOY OK` 2026-08-07T20:15Z, protected deployment run `31214975970`, receiver backup `20260807T201459Z`; `migration=none`, `config.php` untouched, no rollback). Superseded the same day, both now **historical**: `8ef68744cc3091fa7a43b9a37e1afac249e65091` (PR #255 — the avatar matched on the immutable suite subject; deploy `31154615603` `DEPLOY OK`, backup `20260807T063816Z`) and `a9020ac7c93bb78ecc7e4c6316b5b103f484dd9a` (PR #254 — app-drawer sidebar and icons; deploy `31147442688` `DEPLOY OK`, backup `20260807T042719Z`). Superseded detail: `5fbd91c39c20895e454ced6c83a24d8a934861f0` (the 8 West IT 365 app drawer + the Phase 6 completion boundary + backlog entries; `AUDIT OK` then `DEPLOY OK` 2026-08-07, receiver backup `20260807T033342Z`; `migration=none`, `config.php` untouched, no rollback; **verified by EXECUTING the deployed drawer on the production PHP** — it renders 1,385 bytes with the nine-square waffle, shows the honest sign-in prompt without a suite token, and leaks no app list; zero PHP fatals and zero HTTP 500s after the deploy). Superseded detail: (PRs #243/#246/#247 — the 6.3b compliance evidence packs, the CI orphan fix and the client-report range-link fix; `DEPLOY OK` 2026-08-06, receiver backup `20260806T092927Z`; `migration=none`, `config.php` untouched, no rollback; verified by EXECUTING the shared signal gatherer against real production data after the deploy). Superseded detail: (PR #241 — the `cfg()`-arity hotfix; `DEPLOY OK` 2026-08-06, receiver backup `20260806T072422Z`; `migration=none`, `config.php` untouched by the workflow, no rollback; the fix was verified by EXECUTING the deployed render path on the production PHP CLI in both switch states, not merely by the workflow's `DEPLOY OK`). **Historical next-baseline record at that time: `90af18f0083855728099b482da1bf34a4d679f93`.** The deploy target is now EC2 — see 1E.2. |
| **1E.2** | **EC2 production re-baseline & protected-deployment retargeting** | **COMPLETE (2026-07-18).** Receiver retargeted to EC2; audit reconciled to `AUDIT OK`; controlled adoption recorded `28b8d537…`; protected deployments are operational. This is infrastructure/deployment completion, not product-v1.0 completion. |
| 2 (delivered slices) | Proactive monitoring & smart alerting | **PARTIAL against the original Phase 2 scope.** Core telemetry, service monitoring (2.1), the escalation-chain reminder core + Teams channel (2.2), dynamic baselines + anomaly review (2.3 slice 1), and the NOC dashboard + per-site drill-down (2.4) are delivered as bounded slices. **2026-07-19: baseline-anomaly alerting (2.3 slice 2) and dependency-aware notification suppression (2.3 slice 3) are implemented in code, both DEFAULT-OFF** — `alerts.baseline` absent = byte-identical, and no `alert_dependency` policy key exists until an admin authors one; **turning either on in production is its own approval-gated release, not done** (see `docs/PHASE_2_3_2_BASELINE_ALERTING.md`, `docs/PHASE_2_3_3_DEPENDENCY_SUPPRESSION.md`). **NOC acknowledge-from-the-board (2.4 slice 3) shipped 2026-07-19** — the ack delegates to the existing reviewed `alerts_action.php`; no NOC file gained a write path. Smarter Alerts v1's portal and workflow schema are live; Windows sensor acceptance remains open. The custom-metrics follow-up is source-ready and awaits its own release. Still incomplete: SMS/push channels, richer dependency modelling, later sensor breadth, and founder-configured production use of the remaining gates. |
| **3** | **Patch & Software Management** | **PARTIAL against the original roadmap.** Windows Update scan/report and winget actions exist; ring rollout, health-gated promotion, automatic rollback, full compliance, and license-management scope remain incomplete. |
| **4** | **Automation & Self-Healing** | **PARTIAL.** Substantial code and read-only review surfaces exist, but controlled activation, complete capability coverage, and production evidence remain unfinished. |
| **4A** | **Automation production audit & controlled activation** | **next priority after Phase 1E.2 — in progress; NOT complete** (Phase 1E.2 is the single immediate priority; see the priority order below) |
| **4A.1** | **Automation production-readiness audit surface** | **released and visually accepted — read-only visibility slice (no activation)** |
| **4A.2** | **Automation execution containment & safe defaults** | **released and visually accepted — DEFAULT-OFF scheduled-script gate, saves never activate, toggles gated server-side (no activation)** |
| **4A.3** | **Automation safety inventory & review packet** | **released and visually accepted — read-only review surface deployed to production at `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`; `production_ready`=false; activated nothing** |
| **4A.4** | **Version-bound automation approval gate** | **RELEASED and browser-accepted; activates nothing; `production_ready`=false.** Approval bound to the exact current revision; ON toggle + both autonomous dispatchers require version-bound approval; append-only decisions. **The migration WAS applied** (adopted via the incident-bound recovery after deploy `29515119556` failed its verifier; an incident-bound recovery receipt exists under the deploy-state backups). `automation_approval_decisions` existed with **zero rows** when this row was written — **no longer true**: as of 2026-08-08 it holds **19 decisions** (all user 1, 2026-07-29/30, including one rejection), and 6 schedules plus 1 automation are enabled with both masters armed. See the automation record-correction section near the top. The gate itself behaved correctly — every activation is traceable to an approval of that exact revision. Deployed to production at `8888f50278d4a34349461f98b6064630d430965f`; accepted production has since advanced to `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`. |
| **4A.5** | **Script Library Safety Audit** | **implemented in code; read-only; activates nothing; `production_ready`=false.** Classifies every saved script by content-risk signals (destructive / elevation / remote-exec, etc.), AI-review status, declared risk, and reachability by an enabled schedule/automation — the script body is read only to derive signals and is never shown. No engine/migration/config change; Phase 4A remains NOT complete. See [`docs/PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md`](PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md). |
| **4A.6** | **Automation Review Closeout** | **implemented in code; read-only; activates nothing; `production_ready`=false.** Closes the last two `audit_pending` surfaces: a self-healing-playbook review (actions classified via the 4A.5 catalogue, operational impact, library presence, enabled references) and an activity-history verification that classifies each run strictly from real job evidence (`done`=success only; a missing/absent job is never success; counts are the recent window not all-time; an empty result is ambiguous — no activity OR unavailable — never "nothing dispatched"). Readiness reports all three non-gated audit surfaces (`script_library`, `self_healing_playbooks`, `activity_history`) as `review_available`; no engine/migration/schema change; Phase 4A remains NOT complete. See [`docs/PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md`](PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md). |
| **4A.7** | **Approval coverage roll-up** | **released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27); read-only; activates nothing.** The readiness panel now shows real version-bound approval coverage — scripts, scheduled scripts, and event automations, each with effective-state counts in the fixed 4A.4 state order — instead of only "gate on unverified." Unavailable approval storage is reported as unverified, never as coverage; an approved count remains one prerequisite among several (master switch, individual enablement, AI review) and never implies readiness. Phase 4A remains NOT complete. See [`docs/PHASE_4A7_APPROVAL_COVERAGE_ROLLUP.md`](PHASE_4A7_APPROVAL_COVERAGE_ROLLUP.md). |
| **4A.8** | **Assistant activation bound to the version-bound approval gate** | **released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27); the migration WAS applied via the protected migration mechanism (receipt `20260728T015047Z`, verification `ok`, full DB backup first, applied artifact byte-identical to the repository-pinned checksum); approved nothing AT THE TIME — `automation_approval_decisions` had 0 rows when this shipped; it holds **19** as of 2026-08-08, one of them the assistant's own fingerprint (decision id 1, 2026-07-29).** The assistant is usable iff `ai.enabled` AND approval of its exact current fingerprint (provider/model/prompt-hash/type-catalog — never a secret, so key rotation never invalidates an approval); generate/analyze refuse (403) before any provider call, budget use, or audit row; the Approvals page gains the assistant as a fourth subject (same typed-phrase, append-only flow). Phase 4A remains NOT complete. See [`docs/PHASE_4A8_ASSISTANT_APPROVAL_BINDING.md`](PHASE_4A8_ASSISTANT_APPROVAL_BINDING.md). |
| **4A.9** | **Computed production readiness** | **released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27); read-only; activates nothing.** The readiness panel's `production_ready` is computed from injected 4A.7/4A.8 evidence — true only when every script, schedule, automation and the assistant are approved at their exact current revisions (anything missing, unavailable or ambiguous fails closed); even a true verdict is a coverage snapshot, not a release sign-off. **Historical release-time state:** false with 0 approvals. That count is superseded by the measured 2026-08-08 posture (19 decisions, 6 enabled schedules, 1 enabled automation) in the automation correction above. Phase 4A remains NOT complete. See [`docs/PHASE_4A9_COMPUTED_READINESS.md`](PHASE_4A9_COMPUTED_READINESS.md). |
| **4B** | **Self-Healing v2 and tenant script sharing** | **LIVE FOR BOTH ACTIVE TENANTS (2026-08-22; SIGNAL SCOPE NARROWED 2026-08-24).** The four ordered migrations, application, one-minute runner, and passive verifier are live. The named `8WV-FRANKIE` canary first proved one real `healed / alert_resolved` outcome with zero foreign-device or foreign-tenant runs. Frankie then authorized direct pre-launch activation: both tenants own all 47 Built-in scripts and each has an enabled global signal policy. Production feedback exposed BITS and Windows Update as invalid continuously-running service signals: both are normally idle Manual/Trigger Start services, so those monitors and automations are Off and their scripts remain manual. Each tenant now has four exact approved/enabled v2 rules covering three guarded repairs. Community publish/import/upgrade gates are literal true and withdrawal remains available. The Community shelf honestly starts with zero publications/imports; no fake share was manufactured. Future real alerts and tenant publications provide the product feedback loop. See the [`canary record`](deployment/SELF_HEALING_V2_FRANKIE_CANARY_2026_08_22.md) and [`production activation record`](deployment/SELF_HEALING_V2_PRODUCTION_ACTIVATION_2026_08_22.md). |
| **Runtime consolidation** | **Cron split-brain elimination + PHP diagnostics relocation** | **released to production at `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`; activated nothing. Detail below.** |
| **LAN** | **Network discovery, Wake-on-LAN & push deployment** | **Shipped to production 2026-07-22 (PRs #138–#141, deploys `29925366553`/`29936650352`/`29942402897`/`29944156779`) behind the independent DEFAULT-OFF gates `lan_discovery.enabled` and `lan_deploy.enabled`; both additive migrations applied founder-executed after mysqldump backups.** Agents 1.7.0+ scan their own /24s and report to the new Network page (nodes grouped by client → network, `matched_agent_id` badges); Wake-on-LAN works via an online agent on the segment (device-page + Network-page Wake buttons); push-deploy queues `lan_deploy` jobs (ticket-authed patched MSI, release-pinned hash, identity → stored-credential → console-prompt auth ladder, AES-256-GCM credential store decrypted only into the claiming agent's job). **Production state: `lan_discovery` ENABLED (first live scans recorded same day); `lan_deploy` remains OFF pending the 1.8.0 rollout (canary posture, `fleet_wide=false`) and a founder flip.** The rollout surfaced and fixed the sticky canary-opt-in incident (PR #141 — per-device update opt-ins are now consumed on first reach; stale flags cleared). The PR #137 security-hardening batch (self-update trust anchor, RBAC, headers, svc query-signing) shipped in the same round (deploy `29915320558`). **Follow-up (2026-09-01, Windows-only scope):** the Network page now verifies push-deploy outcomes — each node touched by a `lan_deploy` job carries a verdict tag (`queued`/`deploying`/`installed…`/`enrolled`/`deploy failed`/`never enrolled`) computed from the job's per-target output and the matched agent's `enrolled_at` (a match predating the install does not count; a 1-hour grace separates "installed…" from "never enrolled", whose tooltip names the real suspects). Portal-only change: no agent, schema, or contract change. |
| 5.1 | Technician Workspace slice | **COMPLETE as a bounded slice; founder-accepted 2026-07-18.** This does not complete original Phase 5. |
| 5.2 | Live background terminal slice | **COMPLETE as a bounded slice; founder-accepted and activated 2026-07-18.** This does not complete original Phase 5. |
| 5 (original phase) | Modern Remote Tools & Technician UX | **PARTIAL.** Workspace and terminal slices exist; the remaining background tools, remote-session hardening/recording/audit, mobile app, and command palette remain. |
| 6 | Security and broader endpoint coverage | **COMPLETE against the founder-ratified Phase 6 boundary (2026-08-06), with the accepted gaps recorded above.** Completion does not erase those gaps or complete every original-roadmap security capability. |
| 7 | Multi-tenancy | **COMPLETE AND LIVE FOR POOL ISOLATION, LIFECYCLE, SIGNED TENANT PROVISIONING, AND FIRST-ENDPOINT ONBOARDING.** T-0 through T-5, T-7, endgame Slices A-C and both remediation rounds are deployed; T-SR is GO. The lifecycle/reclaim behavior first shipped at `55d6575987c6e36871aa7e82bc0709cee709331f` via protected deploy `31460685148`, with post-deploy audit `31460737023`, and remains in current production. It fulfils T-0's reclaim ruling: suspend/close atomically move non-archived endpoints to the exact reserved house client `8 West Reclaimed Devices`, preserve first origin, disable keys, stop pending jobs/tool/patch work, skip pending alert deliveries, dead-letter undelivered service-outbox rows, update status, and audit. Reactivation is status-only: device/key restoration is deliberate/manual and stale queued messages remain retired. Customer tenants are created only through the HMAC-authenticated 8 West ID receiver with an atomic durable receipt; the former browser/config one-slug doorway is retired. Rollback to `single` is forbidden. See [`PHASE_7_POOL_ACTIVATION_READINESS.md`](PHASE_7_POOL_ACTIVATION_READINESS.md). |
| **7.3** | **SNMP network discovery and monitoring** | **PARTIAL.** Per-client SNMPv3 secrets/tests, bounded discovery, exact-device health/history, tenant-owned availability incidents and traced email delivery, latest interface state/current traffic plus error/discard history/charts, LLDP latest-neighbor/topology, and exact-interface link-down/utilization/error/discard rules are deployed and accepted default-off. Agent 1.21.0 is signed/published only for RPM-DC1; bounded health/interface-history/LLDP/rule evidence exists and every canary gate and policy is back off. Richer inventory, traps, broader-vendor acceptance, and the non-SNMP 7.3 siblings remain open. |
| 8 | Service operations | **HISTORICAL MILEPOST-REPOSITORY ASSESSMENT: PARTIAL.** The July 18 score recorded the then-visible Safeharbor alert-ticketing seam and Milepost's internal executive report; it is retained rather than recalculated from later cross-repository delivery. Current ownership is explicit: Safeharbor owns help desk/workflows/versioned goals and SLA clocks/technician time/customer portal/scheduled archived reports, while Milepost supplies tenant/asset/telemetry context only. |
| 9 | AI copilot | **Predominantly UNBUILT.** The governed-action scaffolding is useful groundwork, not the original Phase 9 product capability. |

### Original strategic-roadmap capability re-baseline (2026-07-18)

The original June 29 roadmap contains **36 distinct product-foundation and headline capabilities** across
Phases 1–9. The counts below preserve the **2026-07-18 Milepost-repository baseline**; they are historical
and are not recalculated from later work in Safeharbor, 8 West ID, or Coastmark. Using a strict definition —
COMPLETE only when the original scope is delivered and accepted,
PARTIAL when useful code/slices exist but scope or acceptance is missing, and UNBUILT when no implementation
evidence exists — the historical baseline is:

| COMPLETE | PARTIAL | UNBUILT |
|---:|---:|---:|
| 1 | 21 | 14 |

The complete capability-by-capability matrix, evidence limits, and unverified original KPIs are in
[`docs/ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md`](ORIGINAL_ROADMAP_CAPABILITY_BASELINE.md). Bounded
repository sprints such as 5.1, 5.2, and 5.3 are real delivered increments; they must not be mistaken for
completion of the much broader original Phase 5.

### Runtime consolidation (2026-07-16 → 2026-07-17)

Operational correction only. It **activated no feature, flipped no switch, and changed no application
behaviour**; every gate stayed Off and `production_ready` remains **false**.

- **The cron split-brain is eliminated.** The live crontab had been executing
  `public_html/8westit/cron/{metrics_rollup,alerts_dispatch,patch_rollout}.php` <!-- allow-stale-path --> —
  a **stale duplicate tree** running 2026-06-28..07-01 code against the **live production database**, while
  the deploy pipeline updated a tree nothing executed. **All five Milepost crons now run the canonical
  portal tree** (`script_dispatch` and `automation_run` were corrected earlier; the other three in this
  work). The three obsolete root copies are quarantined outside `public_html` — moved intact, nothing
  deleted. Root cause was the scripts' own `cPanel cron:` header comments, which an operator had copied
  verbatim into crontab; those comments are now canonical and guarded by
  `tests/repo/core_cron_canonicalization.test.js`.
- **PHP errors are routed outside the deployable tree.** cPanel's system php.ini sets a **relative**
  `error_log`, so PHP wrote its log into the erroring script's own directory. One transient database blip
  created `public/api/error_log`, which the protected deploy correctly flagged as drift and refused —
  **blocking every deployment**. Fixed at the source by the tracked `portal/public/.user.ini` (effective
  because the vhost DocumentRoot is exactly `portal/public` — see U10), plus explicit `-d error_log=` flags
  on all five cron commands, since `.user.ini` is not read by the PHP CLI.
- **The deployment drift gate remains strict — and was deliberately NOT weakened.** It was not taught to
  ignore `error_log`, and no exclusion was added; blinding it would let a genuinely unexpected file hide
  behind the allowance. `tests/repo/php_error_log_relocation.test.js` enforces that it keeps refusing on
  **any** discrepancy, in both audit and deploy mode.
- **The vhost DocumentRoot is now verified** (`public_html/8westit/webapp/portal/public`), measured from the
  live PHP SAPI. This closes **U10**, the longest-standing production unknown.
- **Remaining root compatibility cleanup is in progress** and is deliberately incomplete: the root
  `metrics_history.php` compatibility redirect, and the classification of the root `lib/`, `config/`,
  `installers/`, backups and `README_DEPLOYMENT.md`. **The public root installer directory is UNCHANGED and
  its retirement is NOT complete** — access logs cover only ~1.5 days, far short of the evidence window
  needed to prove no live direct-download dependency, so it was left in place rather than guessed at.

> **Official Phase status wording (do not paraphrase):** the earliest phase is
> *"Real-Time Foundation and Core Hardening. Significant functionality has already been implemented in code
> and exercised in production, while verification, documentation, architectural consolidation, security
> hardening, and rollout controls remain in progress."* See `CLAUDE.md` and
> `docs/PHASE_1A_VERIFIED_CURRENT_STATE.md`.

---

## Phase 3 — Patch & Software Management: PARTIAL

The Windows Update scan/report and winget action core is implemented, but the original Phase 3 scope is
**PARTIAL**. Preserve the working core and deliver the remaining roadmap capabilities as bounded increments.
The known backlog includes:

- **Driver / no-KB targeting** — updates without a KB id (drivers, some cumulative packages) are not
  precisely targetable yet.
- **Machine-context winget limitations** — the agent runs winget as LocalSystem, so user-scoped installs
  may not appear or update.
- **Broader rollout evidence** — more fleet-wide validation data before treating patch actions as
  low-risk at scale.
- **Rollback limitations** — patch/winget actions are fix-forward; there is no automatic uninstall/rollback.

These are tracked as hardening items, addressed opportunistically; none blocks other phases.

---

## Phase 4 — Automation & Self-Healing: PARTIAL

Substantial Phase 4 code exists, but the original capability remains **PARTIAL**: some surfaces are
read-only, controlled activation is unfinished, and the complete production behavior has not been accepted.
Phase 4A must continue to audit and safely activate each of the following, one controlled step at a time,
behind its existing DEFAULT-OFF `config.php` kill-switch:

- the **script library**;
- **scheduled scripts**;
- **event-driven automation**;
- **self-healing playbooks**;
- the **AI Automation Assistant**;
- **automation activity history**;
- the relevant production `config.php` **kill switches** (`automation.enabled`, `ai.enabled`, `tools.enabled`, …).

**Do not claim the script library, scheduled scripts, event-driven automation, self-healing playbooks, the
AI Automation Assistant, or activity history are production-ready until Phase 4A audits them.** Until Phase
4A completes its audit + controlled activation, these features remain code-present but not
production-activated. Flipping any of these switches is a release and requires founder (Frankie) approval
(post-v1.0 governance, 2026-07-21).

**Phase 4A is in progress and is NOT complete.**

**Phase 4A.1 — released and visually accepted.** It added a read-only production-readiness surface on the
*Automatic Fixes* page (`portal/public/automation.php`, driven by `phase4_readiness_snapshot()` in
`portal/lib/automation.php`). It changes no configuration, enables nothing, enqueues no work, contacts no AI
provider, and reports overall production-readiness as **false**. It was deployed through the protected Phase
1E workflow (production advanced to `d699c26e3a02fd0698bf45975408a6b2046cb1cf`) and Frankie confirmed the
panel by authenticated visual check. That check revealed a **pre-existing** condition: `automation.enabled`
was ON in production and one event rule (*Low disk → clear temp*) was ON and had already run successfully
several times. Frankie **manually turned that rule off**; it was not deleted or edited. This is
founder-supplied visual evidence, **not a complete database inventory**.

**Phase 4A.2 — released and visually accepted (containment slice).** It was the direct response to that
finding: a new DEFAULT-OFF `automation.scheduled_enabled` master gate for scheduled dispatch (checked before
any database access), new schedules and rules that always save OFF, edits that can never activate, and both
master gates enforced server-side on the toggles (turning OFF always remains available). It was deployed to
production in the combined Sprint 2.2 + Phase 4A.2 release at `f89a31e944fc1a3a58f3990fbef3f2d3da68875b`;
visual acceptance confirmed the scheduled gate displayed Off (fail-closed), the event gate displayed
truthfully, the contained rule remained Off, and no activation occurred. It **activates nothing** and
completes neither Phase 4 nor Phase 4A. See `docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md` and
`docs/PHASE_4A1_AUTOMATION_READINESS_AUDIT.md`.

**Phase 4A.3 — released and visually accepted (automation safety inventory / review packet).** A read-only
Automation Safety Inventory (`portal/public/automation_review.php`, driven by the pure
`automation_review_snapshot()` in `portal/lib/automation_review.php`) that lets an operator understand the
current automation posture — contained, execution-capable, broad, or unreviewed — before any future
controlled activation. It changes nothing, runs nothing, and approves nothing; `production_ready` is always
false. It was **merged as PR #15 (merge commit `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`) and deployed to
production through the protected Phase 1E workflow**, advancing production from the prior
`f89a31e944fc1a3a58f3990fbef3f2d3da68875b` to `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` (merge push CI
`29446616605`, read-only production audit `29447507663`, protected production deployment `29447870277`;
`config.php` unchanged, no rollback). **Frankie confirmed authenticated visual acceptance ("all green")** —
Automatic Fixes operational, *Review automation safety* loaded, gate states truthful, the inventory
read-only, `production_ready` false, no editable fields / forms / toggles / save / delete / activation
controls, navigation back to Automatic Fixes working, and the accepted client-dashboard route operational;
this is founder-supplied authenticated acceptance evidence. The release **activated nothing**: no schedule,
automation, event rule, AI feature, or tool gate was enabled, and no script, job, playbook, AI request, or
endpoint action ran. The accepted Mission Control client route
`/client.php?id=<canonical-positive-client-id>` remains byte-identical and operational. Historical
successful automation runs do **not** constitute approval, and enabling any event rule or schedule requires a
separate future release authorization. See `docs/PHASE_4A3_AUTOMATION_SAFETY_INVENTORY.md`.

**Phase 4A.4 — installed in code; activates nothing (version-bound automation approval gate).** A separate,
explicit, version-bound production-approval layer (`portal/lib/automation_approval.php`,
`portal/public/automation_approvals.php`, and an append-only `automation_approval_decisions` migration).
Approval is bound to the **exact current revision** via a canonical SHA-256 fingerprint over whitelisted
material fields (the script fingerprint binds a hash of the body; the schedule/automation fingerprint binds
the script fingerprint), so a material edit invalidates a prior approval automatically. The schedule and
event-automation ON toggles — **and both autonomous dispatchers** — now require the master gate **and**
version-bound approval of the exact current subject and its referenced script (AI-generated scripts also
require `ai_review_status = approved`); everything else fails closed, and turning OFF stays unconditional.
Only `approved` satisfies the gate. This slice **turns nothing on** — it approves nothing, enables nothing,
runs nothing, keeps `production_ready` false, and does not apply the migration (a separate Frankie-authorized
database change). Manual technician/admin script execution is unchanged. Accepted production has since advanced to
`28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`; `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` is historical. See `docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md`.

**Phase 4A.5 — implemented in code; read-only; activates nothing (Script Library Safety Audit).** A read-only
GET-only surface (`portal/public/script_audit.php`, driven by the pure `script_safety_snapshot()` in
`portal/lib/script_audit.php`) that classifies every saved library script by content-risk signals (destructive
file operations, service disruption, shutdown/reboot, registry writes, security-tooling changes, remote
download / dynamic execution, elevation, account management, encoded commands), AI-generated-and-not-approved
status, declared risk level, and reachability by an ENABLED schedule or automatic fix. It fills the
`script_library` `audit_pending` gap the readiness snapshot flags, which Phase 4A.3 did not cover. **The
script body is read only to derive fixed risk signals and is never shown, logged, or emitted** (proven by the
hermetic PHP test's no-leak assertion). It changes no execution engine, applies no migration, flips no switch,
approves nothing, and keeps `production_ready` false. See `docs/PHASE_4A5_SCRIPT_LIBRARY_SAFETY_AUDIT.md`.

**Phase 4A.6 — implemented in code; read-only; activates nothing (Automation Review Closeout).** One bounded
GET-only surface (`portal/public/automation_closeout.php`, driven by the pure `playbook_review_snapshot()` and
`activity_history_snapshot()` in `portal/lib/automation_closeout.php`) that closes the last two `audit_pending`
surfaces. It reviews every built-in self-healing playbook (actions classified via the reused 4A.5 catalogue,
operational impact, library presence, and enabled references) and verifies automation activity strictly from
real job evidence (`jobs.status` = queued/running/done/error/expired plus the two NULL cases): **success is
reported only for status `done`, and a missing or absent job is never counted as a success**. Counts are the
returned recent-history window only, not all-time totals; and because the engine reader returns `[]` for both
"no rows" and a failed query, an **empty result is ambiguous** (no recorded activity OR unavailable history —
indistinguishable) and is never reported as "nothing dispatched." The readiness snapshot now reports **all
three** non-gated audit surfaces — `script_library`, `self_healing_playbooks`, and `activity_history` — as
`review_available` (a read-only review surface exists — not reviewed, approved, safe, or production-ready;
explicit review + controlled activation still required). The SHA-frozen engine functions stay byte-identical;
no migration, schema, cron, or config changed; `production_ready` stays false. See
`docs/PHASE_4A6_AUTOMATION_REVIEW_CLOSEOUT.md`.

**Phase 4A remains NOT complete, but automation is not dark.** As recorded in the current correction above,
approved scheduled and event automation is running under the version-bound gate. That is bounded approval,
not unrestricted production acceptance. New enablement, scope widening or either master-gate change remains
a release requiring founder (Frankie) approval; do not disable already approved work merely to make an older
zero-activation sentence true.

---

## Current priority order (authoritative)

1. **Continue the bounded SNMP roadmap after the accepted exact-interface rules release.** The health,
   interface-history, LLDP, availability-alert, provider-traced delivery, and exact-interface
   link-down/utilization/error/discard rule canaries are complete; their protected migrations and default-off
   portal releases are deployed, and every runtime gate and rule policy is back off. Remaining engineering is
   separately gated: richer inventory, authenticated traps, and broader-vendor acceptance. Keep every
   unrelated activation off throughout.
2. **Operate and monitor signed automatic MSP provisioning as the sole tenant-creation path.** Pool
   mode, lifecycle/reclaim, dedicated receiver auth, idempotency ledger, config activation, first
   external pilot, and Westy first-endpoint onboarding are live. The browser/config one-slug doorway
   is retired. Never revert to `single` now that non-house ownership exists.
3. **Continue the public self-service rollout and first-use guidance.** 8 West ID owns identity,
   email verification, MFA, billing, entitlement, and provisioning eligibility. Milepost owns the
   resulting tenant receipt and endpoint onboarding. Maintain the suite-wide Westy v1 browser-layout
   contract without moving app data, chat engines, product actions, or onboarding authority to the
   shared asset host. Extend the same first-use pattern to other suite apps only through separately
   reviewed releases.
4. **Continue Phase 7 hardening without confusing accepted risk with completion:** the inheriting-table
   PR-2 re-baseline, per-tenant shared-tool enablement, NULL-script copy-on-import, RT-cache partitioning
   and tenant-explicit Safeharbor routing remain recorded debt. Then resume the remaining original-roadmap
   phases according to founder priority. Endpoint software rollout remains separately approved
   client-by-client through the Authenticode gate.

Runbook: [`PHASE_7_POOL_ACTIVATION_READINESS.md`](PHASE_7_POOL_ACTIVATION_READINESS.md).

### Historical dependency-first order — superseded by the founder-approved Phase 7 reordering

The following list is preserved as the pre-Phase-7 ordering it recorded; it is not the current queue.

Work resumes from the original dependency-first roadmap, not from the premature release label:

1. **Finish the outstanding Phase 1 foundation gaps** identified in the capability baseline, while preserving
   the working real-time and protected-deployment paths.
   - **Phase 1F.1 (capability 1.2, policy-inheritance core): implemented 2026-07-18** — one pure reusable
     resolver with documented deterministic semantics, provenance, hermetic tests + a repository guard, and
     an admin-only read-only effective-policy preview; no migration needed (the hierarchy schema already
     existed) and no behavior change for existing consumers.
   - **Phase 1F.2 (capability 1.2, authoring surface): implemented 2026-07-18** — admin-only Policies page
     (device-group CRUD + client-matched membership, allowlist-validated policy documents, scoped
     assignments with etag refresh on every mutation); `thresholds`/`patch_settings` keep their dedicated
     writers and are unauthorable there. Capability 1.2 remains **PARTIAL pending founder acceptance** —
     plus the `parent_id` nesting decision and later-phase reuse. See
     [`docs/PHASE_1F1_POLICY_INHERITANCE_CORE.md`](PHASE_1F1_POLICY_INHERITANCE_CORE.md) and
     [`docs/PHASE_1F2_POLICY_AUTHORING.md`](PHASE_1F2_POLICY_AUTHORING.md).
2. **Complete original Phase 2** monitoring and smart-alerting scope.
3. **Complete original Phase 3** patch/software-management scope without rebuilding its working core.
4. **Finish Phase 4 / 4A** capability coverage, review, and separately approved controlled activation.
5. **Complete original Phase 5** beyond the accepted Workspace, Terminal, and UI slices.
6. Continue through **Phases 6–9** in the original order unless the founders approve a documented
   dependency-safe reordering.

Phase 1E.2 and the July 18 production deployments remain completed operational milestones. They unblock
development; they do not collapse or supersede the original nine-phase product roadmap.

---

## Production Authenticode — separate track

Production code-signing (Authenticode) runs on its own track and does not block feature development.
**Current rollout posture (founder ruling, Frankie, 2026-08-10): the gate is OPEN client-by-client,
not fleet-wide.** Every client must be named and separately approved by Frankie; signing remains
mandatory and is never rollout authorization by itself. The certificate exists — **Azure Trusted
Signing under 8 West Ventures, LLC**, identity validation passed, issued subject
`CN=8 West Ventures, LLC` — and the production signing pipeline is
**implemented**: the manual, dispatch-only `.github/workflows/sign-release.yml` (milepost-signing
environment, OIDC, confirmation phrase `SIGN MILEPOST RELEASE`) signs exe-then-MSIs through the Phase 1C
fail-closed pipeline and emits receipts + Phase 1D immutable-artifact evidence as workflow artifacts only.
**The first signed release EXISTS (2026-07-19):** run `29684322892` produced the signed exe + both
template MSIs (signer `CN=8 West Ventures, LLC`, thumbprint `9E9889775CCA07335FD542B60FBBFA69EC329EC3`,
timestamped, `SIGN RELEASE OK`, receipts + evidence in the workflow artifact). **Later the same day the
`installer_delivery.mode` flip went LIVE (Mary + Frankie approved): production now serves those SIGNED
templates via the Phase 1D immutable path with `require_authenticode=true`,** verified by a fresh
dogfood enrollment (installed service binary `Valid / CN=8 West Ventures, LLC`, real key, device
online — see the 1D row). Signing and immutable delivery are necessary, not sufficient.

> **Historical stopping point, true on 2026-07-19 and superseded 2026-08-10:** signing and immutable
> delivery were live, but the wider-rollout gate still stayed CLOSED pending the §4 founder decision.
> T-SR later returned GO, remediation deployed, and Frankie opened the gate client-by-client. The
> historical closed posture is retained here as a dated record, not current authority.

Ruling in full:
[`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`](security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md) §4.

See
`docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md`, `docs/PHASE_SIGNING_SPRINT_PLAN.md`,
`docs/PHASE_1C_AUTHENTICODE_READINESS.md`, and `docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md`.
