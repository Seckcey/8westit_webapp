# Milepost — Product Roadmap

What Milepost does in production, what comes next, and where each phase stands. This page is not a
release log: do not add dated release entries. Git history keeps every earlier version, and
`bash deploy/deploy.sh --check` shows what is live ([deploy runbook](../deploy/README.md)).

## Facts that rarely change

- Production runs on AWS EC2 (Apache, Milepost's own PHP-FPM service, MySQL 8.0) at
  `https://support.8westit.com`.
- Multi-tenant `pool` mode is live. New customer tenants are created only by 8 West ID's signed
  provisioning call.
- Scheduled script automation has run across the fleet since 2026-07-30.
- Windows agents and installers are Authenticode-signed and delivered byte-for-byte unmodified.
- Product v1.0 was declared on 2026-07-20.

## Current features

### New look, search, and rebuilt technician pages in production

Production serves `5abd0b3dda3c41162a2a5477ce99676dacbd6dc4`. Five releases went live on 2026-11-14 and 2026-11-15:

- `94b796d6` (2026-11-14 12:32 UTC, #910–#915): Android enrollment pages and the secret-page shell, tick-and-act-together on Alerts, one page head with a way back up, the audit-trail words for every action, and Westy's switch count on MSP settings.
- `08c423d9` (2026-11-14 17:51 UTC, #916–#921): one confirm dialog and one head for Windows, Mac and Linux computer pages, one row of tabs (Script assistant becomes a tab), the secret-page shell on enrollment keys and review pages, and a phone-sized bar for ticked alerts.
- `8596cbe2` (2026-11-14 21:20 UTC, #922–#938): network scanning built beside health (a scan never rewrites a device health owns), tab rows on the Health board, Westy, Reports, Protection, Fix library and Updates, an in-page confirm dialog, Mac and Linux Activity history, a glossary of decided words, and one client filter across Alerts, Updates, Software and Network.
- `36c87f27` (2026-11-15 01:19 UTC, #939–#941): Device scan for every client. Each client's admin turns it on with typed consent for an exact range; a kill switch never closes health. Includes migration `2026-11-15_snmp_discovery_consents.sql`.
- `5abd0b3d` (2026-11-15 02:05 UTC, #942): fixes the health renewal gate so a scan being on never cancels health. Between 01:20 and 01:35 UTC health runs were cancelled while the scan switch was on; the switch went back on at 02:05 after two clean cycles.

Every signed-in page uses one shared look: design tokens, a rail that marks the current page
and groups its links, and a top bar with search (**Ctrl K**), **Add computer**,
the app launcher and the account menu. Four areas have plain names in the rail,
the search palette and their page headings: **Protection**, **Scripts and
fixes**, **Team** and **Health board**. The account page is **My preferences**.

**Needs attention** lists the work first, most urgent at the top, with one
primary **Review** and a line that names open network alerts. **All computers**
is one list that searches, filters, sorts and can group by client. **Updates**
shows who is behind by client and site and keeps update plans on the same
page. **Alerts** gives each description the width and has one primary **Review
issue**. **Team** starts from an invitation, Home shows a new workspace its
first steps and a **Recent computers** card, and the sign-in page explains a
refused suite sign-in. The fleet screens (client report, policies, policy
preview, automation, network, software, security, baselines and the script
library) use plain words, and the automation review tables stay inside their
cards.

A second release on the same day fixed what a review of every screen in light,
dark and phone views found. On a phone, a table wider than its card stacks into
labelled rows or scrolls sideways with a hint; Alerts and the Health board's
open alerts are cards; and the Health board fits the screen. The Updates
clients table becomes cards whenever its own card is too narrow for it. The
automation review pages say in plain words what is switched on and what must be
approved before anything runs, and administrators find the server setting names
in a closed **Technical details** fold.

A third release, on 2026-11-11 at 00:12 UTC, gave each page one name in the
rail, the browser tab and its heading, and calls a managed machine a computer
everywhere. Alerts and **Needs attention** have a row menu that opens under
its own button and opens upward on the last rows; usage tiles turn amber at 75%
and red at 90%; alert-triggered fixes have one name; and more tables stack into
labelled rows before they would be cut off.

The latest runtime update replaced 63 files and added none. All 508 files
under `lib`, `public`, `resources` and `cron` match the commit by SHA-256, and
the rollback archive `20261111T001226Z-97ae05068ecc-to-53f94c1e459e` holds the
63 preimages. Production verification covered deployed file hashes, the public
sign-in page, signed-out redirects and an empty PHP error log. Nobody signed in
on production for any of the three releases. The screens were reviewed from the
screens gallery (`portal/tests/screens_gallery.mjs`), which renders every page
screen with made-up data in light, dark and phone views; before each later
release every screen that changed was checked again in all three.

The two approved SNMP monitors resumed 58 seconds after the scoped Stop
began, with zero canceled runs or credential tests and no missed poll. Each
monitor completed two healthy scheduled polls. The following scheduled rollup
completed at **2026-11-11 00:22:01 UTC**. The deployment restored the original
cron files and timers.

[New look PR #815](https://github.com/Seckcey/8westit_webapp/pull/815) ·
[Team, Home and sign-in PR #816](https://github.com/Seckcey/8westit_webapp/pull/816) ·
[Updates PR #817](https://github.com/Seckcey/8westit_webapp/pull/817) ·
[Search and rail PR #818](https://github.com/Seckcey/8westit_webapp/pull/818) ·
[All computers PR #819](https://github.com/Seckcey/8westit_webapp/pull/819) ·
[Plain words PR #820](https://github.com/Seckcey/8westit_webapp/pull/820) ·
[Needs attention PR #821](https://github.com/Seckcey/8westit_webapp/pull/821) and
[PR #826](https://github.com/Seckcey/8westit_webapp/pull/826) ·
[Review tables PR #823](https://github.com/Seckcey/8westit_webapp/pull/823) ·
[Screens gallery PR #822](https://github.com/Seckcey/8westit_webapp/pull/822) and
[PR #824](https://github.com/Seckcey/8westit_webapp/pull/824) ·
[Shared fixes PR #827](https://github.com/Seckcey/8westit_webapp/pull/827) ·
[Fleet screens PR #829](https://github.com/Seckcey/8westit_webapp/pull/829) ·
[Technician pages PR #830](https://github.com/Seckcey/8westit_webapp/pull/830) ·
[Release fixes PR #832](https://github.com/Seckcey/8westit_webapp/pull/832),
[PR #835](https://github.com/Seckcey/8westit_webapp/pull/835) and
[PR #836](https://github.com/Seckcey/8westit_webapp/pull/836) ·
[Names PR #831](https://github.com/Seckcey/8westit_webapp/pull/831) ·
[Alerts row menu PR #833](https://github.com/Seckcey/8westit_webapp/pull/833) ·
[Fleet words PR #834](https://github.com/Seckcey/8westit_webapp/pull/834) ·
[Needs attention menu PR #842](https://github.com/Seckcey/8westit_webapp/pull/842)

### Shared Settings, device navigation, and client People in production

The account menu links suite sessions to **Settings** in 8 West ID. House administrators can
use **Manage Users for This Client** on the bound-client detail page and saved
client confirmation to open that client's People section in the ID hub. The
separate Client Admin shortcut was removed. ID's Organization and Clients and
company sections provide the corresponding discovery.

The ID hub was published first at `1027430bd94a4424a3dcc9b71c5053121bdc2054`.
A signed-in technician with the exact Ventures grant opened the new selected-client
URL without submitting a form. The page showed the roster, owner status, and
ordinary member controls. Ventures had no listed users or verified primary
owner at the check. Actual owner transfer, populated-row changes, and
invitation issuance and redemption remain separate from this verification.

During the preceding Settings release, a signed-in Milepost house administrator
saw the exact Ventures button and ID Settings destination. The local account menu showed **My Milepost
preferences**. A separate existing suite technician session showed
**Settings** linking to ID and kept the client management button scoped to
administrators. Both checks left accounts and forms untouched.

Milepost's local preferences and recovery, MSP Admin, and Platform Operations
still serve their Milepost-owned controls. The shared launcher serves `v0.5.1`,
with the current entitlement checks and retired tiles removed from the registry.

Home’s **Your clients** section and the **MSP Admin** page each offer one
client-directory link. **My preferences** offers one page-content link
for suite security and preferences, with a separate Milepost password form for
house-local recovery. On Windows devices, Overview links to Activity and
Commands displays the recent job history and output. These shipped in the
release before the current one, at `a8132d70ae95d4e37937e9027b032a0271e77a36`;
its navigation checks used synthetic role sessions.

[Milepost PR #811](https://github.com/Seckcey/8westit_webapp/pull/811) ·
[Milepost PR #812](https://github.com/Seckcey/8westit_webapp/pull/812) ·
[Milepost PR #813](https://github.com/Seckcey/8westit_webapp/pull/813) ·
[Milepost Settings PR #807](https://github.com/Seckcey/8westit_webapp/pull/807) ·
[ID Settings PR #222](https://github.com/Seckcey/8_west_id/pull/222) ·
[Settings and access](settings-access.md) ·
[Managed customer behavior](MANAGED_CUSTOMER_DIRECTORY.md) ·
[Shared suite UI](SHARED_SUITE_UI.md)

### Technician employee invitations — live

An internal 8 West Technician with current MFA and an active Client Owner or
Client Admin grant can create a private employee setup link for that exact
managed business in 8 West ID. Milepost verifies the grant and customer
lifecycle through its dedicated service. The verifier and ID authority first
shipped in Milepost `f96450f42058c4aefe08e56cd80b42514fb908f3` and ID
`e5b8dad31565f34a46cd22c4846bd31ce7e961c4`.
The signed-in 8 West Ventures People check verified the invitation control
and the live authority response. Real invitation issuance and redemption
remain untested in production.
[Milepost PR #799](https://github.com/Seckcey/8westit_webapp/pull/799) ·
[ID PR #208](https://github.com/Seckcey/8_west_id/pull/208) ·
[Verifier contract](contracts/EMPLOYEE_INVITATION_AUTHORITY_V1.md)

### Windows device commands — live

Milepost administrators use one queued command form on an eligible Windows
device. It offers PowerShell, Command Prompt, and Restart. Recent commands
retain their results and history. The separate interactive PowerShell terminal
and documented compatibility endpoints keep their existing routes.

The Console change shipped in `7d24f0b7737a7c531f9710c2634a6a535d20bbb1`
and remains included in the current production revision above.
A signed-in administrator verified the single form, its three choices, and
populated Recent commands on a Windows device without submitting a command.
[Milepost PR #801](https://github.com/Seckcey/8westit_webapp/pull/801)

### Historical Westy ticket reset — applied; preserved history verified

The administrator reset is applied. Safeharbor deleted the exact 2,929 approved tickets
and retained 18 protected history parents. Milepost archived and released six exhausted
original claims, preserved the other 16 workflow records and original session/command
history, and retired two failure events plus 189 service events without changing their
payloads, attempts or delivery results. The same eligible alert can receive a new session
and workflow under ordinary permissions and policy.

Original schedules are restored. Signed-in saved sessions retain their original state and
show the historical reset label. Natural minute ticks run without tenant failure and have
admitted a fresh automatic queue. A completed real repair and customer acceptance are
separate evidence. See the
[operator contract](WESTY_ALERT_QUEUE.md#exact-historical-ticket-reset-operator).

### Native agent compiler security — published; runtime readability verified

Four Linux/Mac artifacts containing six Go 1.26.10 executables are published, with
coherent ordinary installer pins and native release tuples. Carrier changes merged
as `79c7ec3f`; artifact source and the unchanged portal marker remain `caa432e3`.
All four files passed the ordinary service's native-open readback; protected recovery
and the verified post-publication capture are retained. Served HTTP downloads,
installed fleet acceptance and macOS trust/notarization remain **Not tested**.
Details: [native Go security publication record](NATIVE_GO_SECURITY_REBUILD_20261023.md).

### Realtime runtime security — deployed; technical verification complete

The additive realtime service runs patched Node 24.22.1 LTS with `ws` 8.22.0 and
`better-sqlite3` 12.11.1 / SQLite 3.53.2. The production image passed all 89 RT
tests, native persistence and old/new/old SQLite recovery checks, a clean package
audit and the normal PR/main CI gates. Actual source/image/runtime readbacks,
local/public health and five reconnected channels passed; existing service
settings, data mount, networks, NPM/RustDesk and HTTPS polling were preserved.
Rollback material and the verified private post-update capture are retained.
Details: [RT security release record](deployment/MILEPOST_RT_NODE_SECURITY_20261023.md).
**Frankie customer acceptance remains Not tested.**

### Mac Remote In M2 and Westy Companion for Mac — portal live; Mac agent 0.6.0 and Companion 0.1.0 published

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
The portal side is live at `241f569b761fe7dcbb98f673c698f0faa75f917c` and Safeharbor's Mac guidance
at `53c9fbb`, both since 2026-10-19. Frankie approved Mac agent 0.6.0 with Westy Companion for Mac 0.1
for all clients on 2026-10-18. On 2026-10-20 at 02:45:47 UTC the protected Mac release tools published
agent 0.6.0 for both architectures and Westy Companion 0.1.0, all built from `8374880` and ad-hoc signed,
not Apple-signed or notarized (like 0.5.0). This replaced the 0.6.0 binaries built from `241f569`
(same agent source) and set `mac_agent.companion_sha256`, so new installs and reinstalls through the
hosted installer get the agent and the Companion. SCOTT's MacBook Pro runs that build, and its installed
Companion is identical to the published zip.

The release left the Mac self-update list (`native_agent_management.releases.macos`) pinning the
`241f569` digests, so from 02:45 UTC on 2026-10-20 the portal refused every Mac self-update to 0.6.0
with "Release artifact digest mismatch" (`portal/lib/native_update.php` checks the digest before
serving; nothing wrong was installed). On 2026-10-21 at 05:07 UTC, with Frankie's approval, the list's
two digests and two source commits were changed in place to the `8374880` build (sizes are unchanged),
under the deploy lock, with the previous config in
`deploy-state/backups/native-macos-0.6.0-8374880-20261021T050758Z`. As the Milepost runtime, both
architectures' manifests build, the artifacts open with matching digests, and the signatures verify
against `update_public_key`. On 2026-10-24 the native Go security rebuild republished both Mac 0.6.0
binaries from `caa432e3` with Go 1.26.10 and moved the installer pins and the self-update list together;
it did not rebuild the Companion (see *Native agent compiler security* above). SCOTT's MacBook Pro keeps
the `8374880` build until it updates. On 2026-10-19, before the 2026-10-20 swap, the only Mac on 0.5.0 (device 21) updated
itself to 0.6.0. Self-updates replace only the agent, so a Mac that reached 0.6.0 that way has no
Companion until it is reinstalled through the hosted installer. Device 9 is on 0.2.4, which predates
self-update, so it needs one local reinstall anyway. Fleet-wide automatic native updates stay off, so an
administrator moves each Mac with **More actions → Update Milepost agent**. Still open: reinstall device 9 and any Mac that self-updated to 0.6.0 so they
get the Companion, have the Mac release tools update the self-update list along with the installer
pins, and physical-Mac lab evidence. Details:
[Remote In M2](MACOS_REMOTE_IN_M2.md), [Westy Companion for Mac](MACOS_WESTY_COMPANION.md) and
[Mac agent operations](MACOS_AGENT_OPERATIONS.md#publishing-a-mac-agent-release).

### Shared client directory and device links — live; eight active clients verified

The shared directory, same-UUID restore, explicit portal-only identity creation and provider + UUID
device route `client.php?provider=<slug>&customer_id=<UUID>` are deployed at
`caa432e3fc2f798fd028b9af90800ea670c0bded` ([PR #753](https://github.com/Seckcey/8westit_webapp/pull/753)).
The protected admission artifact is applied and its completed schema/guard state is verified. All 482
deployed runtime files match that source. Six legacy businesses are proved by the protected birth-pinned
roster snapshot; Lifestyle has its genuine restored v3 and Valley Farm Markets its genuine created v1.
Both channels accepted the ordered Lifestyle events and Valley births with known HTTP 200 outcomes.
The current canonical directory has exactly eight active clients and excludes the retired canary.

Coastmark's genuine original-user directory read and all eight Billing links passed. It retains nine
local records, eight active, with the inactive duplicate and financial history preserved. Directory
membership, configured delivery routes and background schedule state remain separate: the six-entry
legacy snapshot adds no sender scope, and bounded one-shot delivery does not establish that recurring
jobs resumed. Details and evidence: [current directory closeout](MANAGED_CUSTOMER_DIRECTORY.md#current-closeout--2026-10-23),
[portal-only identity](PORTAL_ONLY_CUSTOMER_IDENTITY.md) and [shared metadata](suite-customer-metadata.md).

At source
`0e5ae2e`, the owner reran 459 focused PHP checks, 61 affected tenancy/approval guard checks, 75 MySQL
checks (23 core and 52 identity-lifecycle) on MySQL 8.0.46, and three changed-source PHP lints; all
passed. This retains both the literal-SQL tenancy guard and the identity-library separation check.
The MySQL proof includes the dedicated restricted non-house sender, real-row legacy-roster provenance,
admission migration/guard checks and exact restored-chain delivery. The concurrency/commit-fault
fixtures use synthetic PDO hooks. Production evidence covers the scoped directory, lifecycle/delivery
and genuine Coastmark paths above; it does not establish every editing/save, keyboard, provider or
customer acceptance path. The source merge's [Milepost CI](https://github.com/Seckcey/8westit_webapp/actions/runs/40002005959)
and [browser contracts](https://github.com/Seckcey/8westit_webapp/actions/runs/40002005804) passed at the exact merge commit.

### October 7 pre-marketing work

The founder's thirteen requested improvements, implementation order, ownership
boundaries and acceptance criteria are tracked in the
[pre-marketing backlog](MILEPOST_PRE_MARKETING_BACKLOG.md). The current companion
connection repair retains its existing worker and release sequence. This planning
record does not claim the requested features are deployed or accepted.

The UniFi account-sites and provider dashboard release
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
Central readiness.

### Windows Agent 1.27.0 / Companion 0.1.21 — release preparation

The next normal Windows package is Agent **1.27.0** / MSI **1.27.0.0** /
Companion **0.1.21**, retaining Codex runtime **0.160.1**. Frankie approved the
whole-fleet automatic rollout with existing device holds preserved; 8WV-FRANKIE
(tenant 1 / agent 4) is the optional first device. Source preparation does not
mean signed, published or installed. The portal and realtime backend must both
accept hello v2 before agents ship; the coordinator's realtime deployment is
still a separate prerequisite. `lan_deploy.enabled` stays off. See the
[current release boundary](WESTY_NATIVE_DELIVERY_RELEASE.md#current-release-boundary)
for scope and evidence requirements. The 1.26.24 / 0.1.20 receipts below remain
historical and do not attest to this candidate.

### Westy automatic alerts — controlled repair verified; supported intake active

The ordinary minute scheduler is operational. After the single owner-laptop case
passed, supported tenant-1 automatic alert intake resumed through its normal
control on November 5, 2026 UTC; saved revision 9633 has `stopped=false`.
Duplicate legacy event fixes remain off. Weekly maintenance is on and approved;
the repaired dispatcher has completed its normal tick without an internal error. Signed
automatic agent updates and the tenant-1 future-enrollment terminal selection
are enabled. Existing monitoring schedules remain enabled. Device tests were
limited to 8WV-FRANKIE. Frankie subsequently authorized clearing the cleanup Stop
on NEXGEN-JOSHK and the update hold on NEXGEN-TOUCHSCR; both saved controls were
verified at revision 2. No client-PC test was added. See the
[feature activation record](deployment/MILEPOST_FEATURE_ACTIVATION_20261105.md)
for current operational evidence, the next weekly run and acceptance limits.

Saved diagnostics now distinguish automatic authorization from actual execution.
An expired or unconfirmed check leaves the diagnosis inconclusive. The internal
native pilot expired without a confirmed start or result, and its original
Safeharbor ticket reached `needs_human` through the normal grace period. Installing
the signed agent and Companion is verified separately from native execution.
The [SYSTEM delivery compatibility floor](WESTY_TERMINAL_DELIVERY.md) is published
and verified at `3b022025a86dde3209e59e7f8be2282d72100789`. The later native release
`8cd4c4358ca5d81e2d9329004e6f0258ab77dcc3` passed final main CI and normal signing,
and its portal and media publication were verified. Classic inspection 11520
verified Agent 1.26.24 / Companion 0.1.20 installed on agent 4; no running Companion
process was observed. Native delivery allocation was activated for tenant 1 /
agent 4 only on November 5 UTC. Session 36 then exposed a freeform routing gap
before any job was created. PR #783 merged that route correction and the removal
of redundant Approve/Abort dialogs at `d8cfdf31344ad852ed9db8ee0733ff0b086f4413`.
Its six main CI jobs and 41 steps passed, but its separate publication was held
before invocation when Frankie directed one consolidated workflow. The combined
release, including PRs #783–#786, was published once at
`4ea0b77074edfda3deb173eb2ecb3f93089d325a` on November 5 at 06:29 UTC.
All 495 deployed runtime hashes, the unchanged publisher's drift check, protected
rollback and exact retention outcome were verified. Native execution and repair
were subsequently proved by the single case below.
The [native delivery release record](WESTY_NATIVE_DELIVERY_RELEASE.md) separates
source, installed state, activation and acceptance.

The consolidated implementation uses the existing diagnostic driver, queue,
native execution and ticket history. On Windows 11, it checks current Windows
and driver updates first, installs applicable updates by their full identities,
then checks the original symptom before further diagnosis and repair. Windows 10
gets a Windows 11 compatibility and upgrade recommendation; an unmeasured
hardware requirement stays unknown. Staff recommendations and useful prior-case
findings use existing case and report surfaces. No new CRM, queue or migration is
part of this design. Required exact-candidate PR/main CI passed, including the
quiet Windows Update and prerequisite-recovery regressions.

**VERIFIED — controlled owner-laptop acceptance:** session 37 on 8WV-FRANKIE
completed six native SYSTEM jobs (11524–11529). One Defender and three driver
updates installed successfully; the independent update scan found none remaining
and no restart pending. Westy then started the deliberately stopped Spooler and
separately verified it Running with Automatic startup preserved. Original alert
3232 recovered through normal monitoring at 06:52:25 UTC. Safeharbor ticket 3104
accepted `resolved` version 8 at 06:52:56 UTC, and its signed-in page displayed
Recovery verified. The saved report and useful follow-up survived a page reload.
This proves the controlled service case, not an unsolicited client incident,
end-to-end printing, USER-context control or universal device coverage.
The update batch required one operator approval for potentially disruptive
driver changes; the other five steps ran automatically. This exposed a missing
authorization context: the reviewer received generic maintenance scope instead
of the approved Windows/driver update-first scope. [PR #787](https://github.com/Seckcey/8westit_webapp/pull/787)
corrects that input and includes the validated server stage without changing
independent review decisions. Its focused regression failed against the old
source; the corrected SYSTEM suite passed 506 assertions. Standalone limits,
Stop, Deny and concrete effects outside the authorized scope remain effective.
The correction merged at `5786da26ffc4e82966875bbaadb388904cdd95da` after all
six PR CI jobs and 41 steps passed; the same six main jobs and 41 steps passed.
One unchanged-stock publication completed at **07:56:38 UTC on November 5**.
All 495 runtime hashes, zero drift, site health, the three-file rollback and
exact retention outcome passed independent readback. Normal UI review saved
Assistant decision 69 at 07:57:50 UTC for material `53790a14c8bd…`; prior
decisions and all rollout controls were preserved. Case 37 remains the sole
live proof, with its operator-approved update preserved. The context correction
has source/regression proof, not a second live-model or endpoint test.

The original storage case has an accepted hardware-upgrade outcome and a verified
`no_device_contact` notice; that original notice sent no email. Its normal status refresh now
settles the saved finding without submitting another outcome. The
[portal outcome release record](WESTY_PORTAL_OUTCOMES_RELEASE.md) contains the
runtime, rollback and signed-in evidence. Execution history, original receipts,
ticket ownership and explicit Stop choices remain intact.

**VERIFIED — retained outcomes and staff email status:**
[PR #789](https://github.com/Seckcey/8westit_webapp/pull/789) extends later case
recall with retained native upgrade suggestions and each saved hardware finding's
measurements, options, execution and notice evidence.
[PR #790](https://github.com/Seckcey/8westit_webapp/pull/790)
reads Safeharbor's separate signed staff-notice status through the existing
hardware tick and caches it in the existing finding JSON.
An unavailable current read retains the previous observation as history; it does
not present that old result as a new successful check. Safeharbor owns the normal
staff email dispatch and its separate notice/attempt records. Combined source
`1ec0d75d9e4ea800c0150a98c8def5c6c8116f5d` is published after exact main CI;
all 495 runtime hashes, recovery material and preserved controls passed readback.
Live read-only retrieval returned the verified repair in session 37 and the
hardware recommendation in session 33 with measurements, useful options,
accepted handoff and the separate successful staff-email observation.
The original fifth scheduled email attempt received Graph HTTP 202; connected
Outlook metadata independently confirms mailbox receipt by Frankie. The original
device notice remains `no_device_contact`, and the hardware case stays open for
an actual upgrade and fresh symptom recovery. Earlier failures and uncertainty
remain in history. Synthetic tests establish later reasoning-input inclusion;
the live check retrieved existing cases without creating another incident.
No Milepost migration, model retraining or new endpoint demonstration is part of
these changes. See [retained outcome behavior](WESTY_NATIVE_DELIVERY_RELEASE.md#retained-repair-and-hardware-outcomes).

The accepted scope
was **one** agent-4 case with applicable updates, an actual repair, fresh
original-symptom recovery, an accepted linked Safeharbor update, and useful saved
and retrievable findings. Frankie removed the second-live-case requirement on
November 5 UTC. Focused synthetic tests cover retrieval; no second incident or
laptop demonstration is required. Frankie's subsequent finish-line clarification
also accepts a genuine hardware limit with useful upgrade-options email to him
or the explicitly linked device owner. Each repair outcome and upgrade suggestion
must remain available to later scoped reasoning with its evidence and unresolved
follow-up. A saved recommendation alone does not establish that email was sent,
hardware was installed, or the original symptom recovered.
The software-repair case and the already-authorized supported tenant-1
shared-driver activation are complete. A 06:52 UTC inventory read found eight of eighteen Windows
workstations meeting the native version floor, four with fresh SYSTEM presence;
current authority, alert eligibility and Stop still apply. Ten workstations need
a newer native agent, including six Windows 11 devices on 1.25.2. Broader agent
installation is a separate dependency, not an implied fleet update. The exact
selected-device decision packet covers agents 5/6/7/12/13/14 at RPM, Soft Tissue
and Thornton. At 07:58:05 UTC all six still reported 1.25.2, with no update hold,
selected target or active job; only 7 and 12 were online. The packet binds the
published signed Agent 1.26.24 / Companion 0.1.20 package to this release and
case 37. That was the pre-selection snapshot. Existing direct release and client
rollout authority subsequently covered six normal selected updates, each saved
once. At **08:33:55 UTC**, RPM-STEPH (7) and PTSERVER (12) reported Agent 1.26.24
and fresh SYSTEM presence. RPM-001 (5), RALLS-HOME (6), DESKTOP-MR73Q97 (13) and
S16 (14) were offline with durable 1.26.24 targets. Their installations remain
pending normal check-in. These installation records do not prove an actual client
repair case; no client diagnostic test, Josh action or fleet-wide toggle was used.
Weekly maintenance remained off in that historical selected-update snapshot.
The subsequent [feature activation](deployment/MILEPOST_FEATURE_ACTIVATION_20261105.md)
records the current weekly switch, fleet update and named device-control changes.
See the [acceptance record](WESTY_NATIVE_DELIVERY_RELEASE.md#verified-publication-and-single-case-acceptance)
for the original case evidence and limits.
The [workflow guide](WESTY_MSP_WORKFLOW.md#controlled-activation) describes
capability-policy admission; availability does not prove execution or recovery.

#### Historical September 17 internal pilot

The following records the September 17 pilot, including its then-current
agent-4 restriction; it is not the current capability-policy scope.

Frankie authorized the first implementation toward unattended routine support.
The release adds sampled Windows performance diagnostics, database-service
discovery and bounded same-customer case recall to the existing Westy workflow.
Existing exact command approvals and independent recovery checks still apply.
The paired Safeharbor/Coastmark release adds covered-service completion without
invented labor or an extra invoice.
Fresh September 17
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

The subsequent local/server investigation is complete: those four tasks ended,
no drill firewall rules remained, and their original results are unknown. The
closeout code shipped as `7135ab5` through PR #509 and protected release on
September 17. The signed-in page and deployed validator accepted the four actual
jobs and diagnostic evidence. PR #511 replaced the stalled native browser dialog
with a required acknowledgement checked by the server. Both the synthetic browser
test and the signed-in live closeout now pass. Four append-only receipts recorded
at 15:56 UTC say **ended; original result unknown**. Original job rows are unchanged,
no command was rerun, and closeout writing is off again.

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
Automatic fleet installation is prohibited; a multi-computer deployment UI is not implemented. The reviewed scope and internal pilot are complete.
Frankie approved **$15/device/month** as the standard Secure Plus selling price for AV/EPP, EDR
and MDR Foundations. The configurable **$5.70 supplier allowance remains provisional**, pending
current Rain invoice and bundle verification. Included components must not be charged twice;
no invoices or charges are authorized.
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

### Recent computers (first shipped as "Recent endpoints") — deployed and verified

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

## Phase status (authoritative)

| Phase | Title | Status |
|---|---|---|
| Real-Time Foundation & Core Hardening | (see official status wording below) | in progress — verification/consolidation ongoing |
| 1B | CI baseline | implemented (CI green on `main`) |
| 1C | Authenticode readiness | implemented; production signing **PROVEN 2026-07-19** — first signed release: `sign-release.yml` run `29684322892` (SHA `b68e338d…`) signed `EightWestAgent.exe` + both template MSIs under `CN=8 West Ventures, LLC` (thumbprint `9E9889775CCA07335FD542B60FBBFA69EC329EC3`), RFC 3161 timestamped, independently verified (`SIGN RELEASE OK`; receipts + immutable-artifact evidence in the run's workflow artifact, founder-downloaded). **Production now serves those SIGNED templates** — the `installer_delivery.mode` flip went LIVE later the same day (see the 1D row and the Production Authenticode section). **Current gate posture (founder ruling 2026-08-10): OPEN client-by-client only; every named client still requires Frankie's explicit approval, and signing never authorizes rollout by itself.** |
| 1D | Immutable enrollment delivery | **LIVE IN PRODUCTION (flipped 2026-07-19, Mary + Frankie approved).** Signed templates + `immutable-artifact-evidence.json` + `signing-manifest.json` hand-placed in the trusted installers directory (unsigned templates parked as `.bak-unsigned` rollback copies); `config.php` set to `mode='immutable'`, `require_authenticode=true`, publisher `8 West Ventures, LLC`, thumbprint-pinned. **Verified end-to-end the same day** by a fresh founder-laptop dogfood enrollment: bootstrap `.cmd` → ticket → verbatim signed MSI → Authenticode `Valid / CN=8 West Ventures, LLC` on the installed service binary → real (non-placeholder) enrollment key → device online in the portal. `legacy` remains the code default and rollback path. Shakeout findings for the backlog: the bootstrap needs an explicit non-admin early-fail (a non-elevated run dies as bare msiexec 1603), and the MSI package should be marked x64 (installs to `Program Files (x86)` — longstanding cosmetic quirk). |
| **1E** | **Protected GitHub production deployment** | **implemented, configured, and previously in controlled production use on HostGator (historical).** First controlled bootstrap: run `29347326080`, SHA `596a2906447de0b465c7e665d7930adce124a591` (historical); prior accepted production `f89a31e944fc1a3a58f3990fbef3f2d3da68875b` (historical). prior accepted production `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` and `8888f50278d4a34349461f98b6064630d430965f` (both **historical**). The EC2 adoption baseline `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15` and the July 18 EC2 deploys `e053b2ffad87b85533d0e98aebc948c2f91b92f6`, `710f8e941fb7eaf6c17462473b5309857994b195`, `d0055d78fa6ddc289d566c49fa1618efb2278c8f` (all **historical**). The Phase 1.6.2 release `b0a92ef3ed6aee32b7d364f2a9d07f63b420e62e` (PR #41; audit `29668745094`, deploy `29669043091`, 2026-07-19; shipped PRs #34–#41) is now **historical**. The velocity-sprint batch `bc6ea86676647a8b90ce5821869c77c9a028331d` (PRs #43–#48; audit `29670670450`, deploy `29670761906`, 2026-07-19) is now **historical**. The round-2 batch `80fd44a734af89aea342e0288ff4ce480dfb6243` (PRs #50–#51; audit `29671978944`, deploy `29672207085`), the round-3 batch `caf7e2690b7997ab533115a14c459364d69301a0` (PRs #53–#55; audit `29672962497`, deploy `29673257557`), and the round-4 batch `0754efea83cea2ef6379ebff66767f9818508cc8` (PRs #57–#59; audit `29674381322`, deploy `29674442850`) are now **historical**. The round-5 batch `bbe11e94e0f9eebb1ae8d3124bad2814a1f8474e` (PRs #61–#62; audit `29674923922`, deploy `29675015671`), the round-6 batch `f0fe9c72a2f92dec8fb66fdde6286e653eab1b54` (PRs #69/#71/#72; audit `29682917232`, deploy `29682970968`), and the round-7 batch `6af5fa78c18413ecd6eab47bd41183c874d8cb58` (PR #77; audit `29684988732`, deploy `29685039640`) are now **historical**, as is the round-8 release `301ede2c3bff987d42e56bc52d73d4bda12be371` (PR #81 — Phase 2.3 slices 2–3, both DEFAULT-OFF; audit `29707954742`, deploy `29707979369`). The round-9 release `8405e8e04249387f2e9ef9d278724b49a4a071cf` (PR #83 — Phase 2.4 slice 3, acknowledge from the NOC board via the existing reviewed `alerts_action.php`, plus the v1.0-proposal row refresh; audit `29710507296`, deploy `29712705909`, 2026-07-20; also the v1.0-acceptance production code) is now **historical**. The round-10 release `e6a08ee6f07cdb22dda5affb4a40a071443fe4c2` (PR #101 + PR #100; 2026-07-21) and the round-11 release `632aaa7c03fe1b1d2d6cfd83bd776294e2cf53f6` (PR #103 — typed self-diagnosing catalog-import errors, sticky import bar, UX-sweep backlog; audit `29795855282`, deploy `29796076963`, 2026-07-21) are now **historical**. The round-12 release `574c331a923cd3651cbce56f032dda7d35811867` (round-12; audit run `29799770056` `AUDIT OK`, protected deployment run `29799804879` `DEPLOY OK`, 2026-07-21; ships PR #107 — multi-provider AI Automation Assistant: per-request Claude / ChatGPT / Grok → model → effort selection validated server-side, three providers behind one dispatch, editable generated scripts — shipped **dark behind the DEFAULT-OFF `ai.enabled` gate** (no provider is contacted until a founder enables it and adds a key); `config.php` untouched, no migration, no rollback). **Separately the same day, the 2026-07-04 script-metadata migration (`portal/db/migrations/2026-07-04_phase4_ai_scripting.sql`, additive columns + backfill) was applied to the production database — founder-authorized and founder-executed (Frankie) via SSH after a verified full backup (`deploy-state/backups/db-migration-2026-07-04-ai-scripting-20260721T022340Z`, full dump 31 tables + scripts-table dump + SHA256SUMS), then schema- and backfill-verified read-only.** This was an explicit founder decision under the post-v1.0 Frankie-only governance, outside the pinned protected-migration workflow (which still knows only `phase4a4_approval_table`); the root cause it fixed: production's `scripts` table predated the 2026-07-04 columns, so the catalog import's first INSERT failed. First real import then succeeded (18 scripts; risk/review/provenance verified in the DB). Round-12 is now **historical**, as is the round-13 release `a8e41d86ca66bd4245e31a1c77a73ffaad005a97` (PR #116 — hosted macOS one-liner installer, DEFAULT-OFF `mac_agent`; audit `29818000583` `AUDIT OK`, deploy `29818629122` `DEPLOY OK`, 2026-07-21). The round-14 release `817143f559f22d627b7b7a17c6df7cdde46830b1` (PR #117 — macOS double-enroll fix, `-once` before daemon start, guard-pinned; protected deployment run `29822213134` `DEPLOY OK`, 2026-07-21; same-day founder-executed operational changes recorded in the header note: Mac agent binaries staged in `installers/mac/`, `mac_agent.enabled` flipped ON) is now **historical**, as is the round-15 release `b6e665220c972ac047a3517fa3e6e188349a42b9` (PR #126 — UX sweep: resizable sidebar, script-library List/Details/Grid views, AI-picker restyle, shared sticky action bars; presentation-only, `MP_ASSET_VER` → `20260721a`; deploy `29874695917` `DEPLOY OK`, 2026-07-21). The round-16 release `bd8e78f9b61084292657e928744e100226f52b69` (PR #128 — outbound-email verify path: admin-only `email_test.php` + Microsoft 365 SMTP recipe; founder-dispatched deploy `29877646122` `DEPLOY OK`, 2026-07-21, after the fail-closed gate correctly REFUSED a truncated-SHA dispatch `29877328570`) and the round-17 release `9ca9124270c74e56393f093c418acd2e46db6d25` (PR #130 — mailer errors carry the SMTP server's full response text; founder-dispatched deploy `29883791263` `DEPLOY OK`, 2026-07-22 — the improvement that surfaced the Entra security-defaults block) are now **historical**. The round-18 release `b65eeb3c8d4108cec26de850b1e662757eaa61ee` (PR #131 — Microsoft Graph mail delivery, OAuth app-only, preferred transport with SMTP fallback; founder-dispatched deploy `29884567878` `DEPLOY OK`, 2026-07-22; outbound email then VERIFIED WORKING via founder-executed `alerts.graph` config + `/email_test.php`) is now **historical**. The round-19 release `fef19dbf99b32fa60215db64a972e2bdd4dfb853` (PRs #133 + #134 + #135 — 72-hour offline-alert window, Mac-only device dashboard with server-side POST refusal, and the self-service forgot-password flow; founder-dispatched deploy `29886689009` `DEPLOY OK`, 2026-07-22 — a duplicate dispatch `29886813115` was then correctly REFUSED by the state gate; `config.php` untouched by the workflow, no workflow migration, no rollback; `2026-07-22_user_email.sql` applied founder-executed after a users-table backup and the reset flow verified end-to-end) is now **historical**. The round-20 batch `ec861b49e67b4f5515344a9c476dbc56156f882a` (PRs #137–#141 — the security-hardening batch (self-update trust anchor, RBAC, headers, svc query-signing), LAN discovery + Wake-on-LAN (agent 1.7.0), the WoL device-page follow-up, LAN push-deploy (agent 1.8.0), and the sticky canary-opt-in incident fix; founder-dispatched protected deploys `29915320558`, `29925366553`, `29936650352`, `29942402897`, `29944156779` — all `DEPLOY OK`, 2026-07-22, each after a read-only `AUDIT OK` (`29915244801`, `29925078807`, `29936519899`, `29942337462`, `29944105590`); `config.php` untouched by the workflow, no workflow migration, no rollback). **Separately the same day, founder-executed via SSH after mysqldump backups of the jobs table: the `2026-07-23_lan_discovery.sql` and `2026-07-23_lan_deploy.sql` additive migrations were applied to the production database and verified** (ENUMs + both new tables present); the 1.7.0 and 1.8.0 template MSIs were hand-placed in the trusted installers directory and SHA-256-verified byte-identical; `config.php` was edited by staged, lint-checked scripts (agent_update targets + `expected_sha256` release pins, `lan_discovery.enabled=true`, `lan_deploy` block added OFF); and the four stale per-device canary flags behind the sticky-opt-in incident were cleared (all satisfied; zero devices remain opted in). The round-20 batch and the two 2026-07-22 evening releases `2b9a5531c8fcd0fa655ae7abc4f271409ac52ddd` (PRs #142 + #144 — 8 West ID SSO + config fix) and `973bc1d799ea365b6b378101d446503bfb40e866` (PR #145 — suite settings sync) are now **historical**. The Phase 4A.7–4A.9 release `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (PR #146 — approval coverage roll-up, assistant activation bound to the version-bound approval gate, computed production readiness; founder-dispatched protected deploy 2026-07-27, receiver backup `20260728T015051Z`; the pinned Phase 4A.8 migration `phase4a8_assistant_enum` applied by the protected migration path — receipt `20260728T015047Z`, verification `ok`, full DB backup first, applied artifact byte-identical to the repository-pinned checksum; `config.php` untouched by the workflow, no rollback) is now **historical**, as are the 2026-08-02 suite-SSO full-tree release `0790a7788fbe5dc0ad5250d59959e7daf61317f5` (run `30768137552`, backup `20260802T213332Z`; **reconstructed migration record, founder-authorized 2026-08-09:** the `2026-08-02_user_suite_subject.sql` migration this release depends on — `users.suite_subject` + `uq_users_suite_subject` — was applied to the production database OUTSIDE the pinned protected-migration mechanism, in the ad-hoc-SSH pattern of that period, and no backup or receipt was written at the time; the column and unique index were VERIFIED live during the 2026-08-09 T-2 pre-migration schema reads, every SSO login since 2026-08-02 has exercised them, and this sentence is the honest backfilled record of that gap rather than a claim the receipt exists) and the 2026-08-05 6.1b b1-chain release `604f56a1970d93d8c0dfd0119a20ae2c9e016774` (audit `30989320194` `AUDIT OK`; deploy `30989450823` `DEPLOY OK`; backup `20260805T083306Z`). The 2026-08-05 6.1b b4 fix-slice release `862a0e77103ff2397e0744a625425cb02feac633` (PRs #229 + #230; audit `31030608269` `AUDIT OK`, deploy `31030801182` `DEPLOY OK`, receiver backup `20260805T173702Z`; `migration=none`, `config.php` untouched, no rollback) is now **historical**. The F6 release `e86351fc262e50be1a6a219314b76013364fc707` (PR #236 — agent self-update runs on battery + the `agent_update_stalled` metric's portal surface; audit `31066599055` `AUDIT OK`, deploy `31067445517` `DEPLOY OK`, 2026-08-06, receiver backup `20260806T030550Z`) and the 6.2 slice-a surface release `01ea3627904ecb6453735730bf493fd246d461b6` (2026-08-06 — **carried the `cfg()`-arity fatal; superseded within minutes, see the incident note in the header**) are now **historical**. The `cfg()`-arity hotfix `68882d837ad83ac648ce716c5201cbf117427695` (PR #241) is now **historical**. The 6.3b release `530bfa55f0fc2b73fd8e66c15dddcf56f22c72ba` is now **historical**. **Historical accepted production SHA `90af18f0083855728099b482da1bf34a4d679f93`** (PR #308 — the Phase 7 **T-SR remediation** release, 2026-08-10T09:40Z: audit `31375061332` `AUDIT OK` — it reported `state matches expected_current (dfa18d81…)` and `live deployable tree matches expected_current baseline`, with `config.php … untouched=true`; protected deploy `31375633281` `DEPLOY OK`, `migration=none`, `config.php` untouched, no rollback, receiver backup `milepost-backup-20260810T094006Z-90af18f…L6LKCT` with its `deploy-receipt.json`, archive checksum `5087d992…` verified receiver-side, `PHP-runtime bounce OK`. It closes **nine** cross-tenant defects across two remediation rounds and turns the T-SR drill verdict from NO-GO to **GO** (record: `docs/PHASE_7_TSR_DRILL_PLAN.md` §11). **Verified by EXECUTION, not by `DEPLOY OK`:** every changed page fetched on the live host answered its auth gate rather than a fatal — ten pages **302** to login, `alerts_action.php` **401**, `api/svc/verify_agent.php` **401**, `login.php` **200** — ruling out the undefined-function/require-chain 500 that `php -l` cannot catch.) Its immediate predecessor, now **historical**: `dfa18d81a9ecadeeb2e160b4e4c3aa901b6e2458` (PR #305 — the Phase 7 **T-7 explicit-tenant-predicate** release, 2026-08-10T05:59Z: audit `31360238989` `AUDIT OK` (live tree matched the expected baseline, no drift); protected deploy `31360347768` `DEPLOY OK`, 57 files changed / 0 deleted against a 173-file baseline, `migration=none`, `config.php` untouched, backup + receipt `milepost-backup-20260810T055953Z-dfa18d81…`, no rollback. A first deploy attempt (`31360290270`) was **refused by the workflow's own gate** for a missing confirmation phrase — fail-closed working as designed, nothing touched. **VERIFIED BY EXECUTION, not by the workflow's exit code**: (a) a read-only probe ran the deployed code with a bound tenant — `alerts_open_count`, `alerts_list`, `scripts_list`, `schedules_list`, `automations_list`, the `tool_actions` catalogue, the device-ownership gate, and `client_dashboard_find_client` all returned real rows, and the seam still REFUSED both an unpredicated scoped statement and a no-tenant statement on the live connection; (b) a DIFFERENTIAL check compared every changed read against its pre-T-7 unscoped form **at the same instant** — **11 of 11 byte-identical, 0 divergent** (dashboard grid 7, status poller 7, alerts list 3, nav badge, scripts 24, schedules 9, automations 1, tool_actions 2, enrollment keys 43 incl. the client-less orphan, ownership gate 7, NOC rollup 78), which is the founder's byte-identical requirement proven rather than assumed; (c) all seven cron logs plus the Apache log show **zero** `MP_TENANCY_*` refusals, fatals or undefined-function errors, with `isolation-watch`, `script-dispatch` and `automation-run` all executing cleanly at 06:00:01Z — after the 05:59:53Z deploy; (d) eleven changed endpoints answered 302/401, no 500s. Production measured the same day: ONE tenant, every scoped row `tenant_id=1`, **zero client-less agents**, and both `tool_actions` rows NULL-tenant built-ins. Its immediate predecessor, now **historical**: `1e070757b4e4919c084bbd7ec7f160469f0bd6c2` (PR #302 — the Phase 7 endgame **Slice C / T-6 tenant-lifecycle** release, 2026-08-10T02:02Z: audit `31348605753` `AUDIT OK` (including the plan-only migration audit — payload pin-verified, no DB connection); protected deploy `31348652834` `DEPLOY OK` **with the pinned `phase7_t6_tenant_settings` migration applied by the protected mechanism** — its SIXTH catalog entry — after a verified logical DB backup `milepost-dbbackup-20260810T020159Z-1e070757b4e4919c084bbd7ec7f160469f0bd6c2.sql` (31,419,225 bytes, SHA-256 `f9a4ff9541e1ab1c44a85364c0df122fedd089346343518739663b892bd861d1`); `MIGRATION APPLIED` with the applier's `schema_ok` acceptance (exact table shape incl. the house seed row); migration receipt `milepost-migration-receipt-20260810T020159Z-…json` `verification: ok`; receiver backup `milepost-backup-20260810T020204Z-…e4oijd` with `deploy-receipt.json`; server-side tooling (migration_lib.sh, remote_migrate.sh, confirm_migration.sh + the NEW T-6 applier) installed to `/srv/8west/apps/milepost/deploy/` immediately beforehand with replaced files in `.bak-20260810`, every install SHA-256-verified byte-identical to the merged repository; `config.php` untouched; no rollback. Ships T-6: `tenants.php` (admin-only lifecycle — create/rename/suspend/reactivate/close-with-RESTRICT, house-tenant protections, per-tenant alert-recipients editor, all audited; **not billing**, deliberately deferred), the pinned suspension closed-list (`tests/repo/tenancy_suspension.test.js`: login T-3 + enrollment T-4 + cron Slice B + NEW svc-write-door and heartbeat refusals that are POOL-MODE-ONLY — the plan's flagged founder question decided lean, refuse-in-pool/tolerate-in-single, recorded for Frank's review in `PHASE_7_T6_TENANT_LIFECYCLE.md` §2), and the `tenant_settings` storage the Slice B recipients reader was already waiting on. **Verified by EXECUTION on the deployed code:** `deploy-state/current.sha` reads the new SHA; `tenant_settings` live with exactly the house seed row (tenant 1, NULL); `mp_alert_recipients()` executed against the production DB — tenant 1 config-sourced (byte-identical), tenant 2 in-app-only reading the NEW table; `/tenants.php` answers 302→login (file live behind the admin gate) and `/login.php` HTTP 200; the cron drivers ran clean post-deploy; zero tenancy refusals, zero fatals. `tenancy.mode` remains `single`; the wider-rollout gate untouched.) Superseded: `76eaaac5ebf496c712711fe0a088570ee5e6c291` (PR #301 — the Slice B hotfix, 2026-08-10T01:40Z: audit `31347681854` `AUDIT OK`; protected deploy `31347713629` `DEPLOY OK`; receiver backup `milepost-backup-20260810T014058Z-76eaaac5ebf496c712711fe0a088570ee5e6c291.VjSnC4` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. Two tolerant `require_once tenancy.php` lines for `automation_run.php` and `script_dispatch.php`, whose require chains (`automation.php`/`scripts.php` → `bootstrap.php`) never load the seam — the Slice B per-tenant loop died on `mp_active_tenants()` undefined on those two drivers' first post-deploy tick. **Honest outage record:** from the Slice B deploy (01:29:47Z) to this hotfix (01:40:58Z) — ≈11 minutes — event automation and scheduled dispatch failed CLOSED every tick (`internal_error=1`; no dispatch at all, never wrong-tenant work; the other four drivers were unaffected). Caught within one cron tick by the deploy's execution verification, not by CI — the hermetic containment fixture's unreachable-DB config stops execution at the connect, masking the undefined function. **Verified by EXECUTION post-hotfix:** all six drivers ran clean against production data with outputs byte-shape-identical to the pre-B baselines, and `script_dispatch` immediately dispatched the delayed catch-up tick THROUGH the per-tenant loop — `fired=1`, traced end-to-end: job 1164 ← schedule 2 → agent 4, `device_tenant=1`, claimed and `done` by the agent within the minute. Zero `MP_TENANCY_REFUSED`, zero fatals, login HTTP 200 in 0.067s.) Superseded: `761ec64fc40d8726285197bc83c08410fbd8cc30` (PR #300 — the Phase 7 endgame **Slice B** release, 2026-08-10T01:29Z: audit `31347177216` `AUDIT OK`; protected deploy `31347216260` `DEPLOY OK`; receiver backup `milepost-backup-20260810T012946Z-761ec64fc40d8726285197bc83c08410fbd8cc30.nsYUuC`; `migration=none`, `config.php` untouched, no rollback. **The tenancy seam ledger CLOSED at 0 files / 0 raw scoped calls** — the cron per-tenant loop landed: six drivers iterate `mp_active_tenants()` inside `tenant_scope()` with tenant-bounded driving reads, the five per-request caches are keyed by (effective tenant, agent), recipients resolve per tenant through `mp_alert_recipients()` (house tenant = config, byte-identical), suspension semantics pinned (a non-active tenant gets NO cron work), and the `global`-scope automation/schedule/rollout hazard is closed structurally. Record: `docs/PHASE_7_SLICE_B_CRON_TENANT_LOOP.md`. Its ~11-minute automation_run/script_dispatch failure and the fix are recorded at the hotfix entry above.) Superseded: `1d0e63ed76a1561996080f58d28ed7045463e334` (PR #299 — the Phase 7 endgame Slice A release, 2026-08-10T01:08Z: audit `31346253677` `AUDIT OK` (live tree matched the `9ad2561…` baseline, no drift); protected deploy `31346302057` `DEPLOY OK`; receiver backup `milepost-backup-20260810T010859Z-1d0e63ed76a1561996080f58d28ed7045463e334.sAqSXT` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. A first audit dispatch `31346112264` was correctly REFUSED by the exact-SHA gate — the operator passed a hand-typed SHA whose tail did not match the real main tip; fail-closed, nothing touched, re-dispatched with the `rev-parse` value. Ships the svc_auth strictness change: `require_service()` no longer tolerates the retired path-only HMAC base for query-carrying requests — the portal verifier is now exactly as strict as the RT backend's (whose fallback was removed in the T-5 tail and whose full-`src/` rebuild is M18-verified). Also corrects the stale "deferred LAN fixes" premise in NEXT.md and the endgame plan (both fixes landed 2026-08-08 in `57f94dd`/`d9b6377`). **Verified by EXECUTION on the deployed code** (server-side signed probes, secret never printed): a query-carrying svc POST signed over the retired path-only base now answers `401 Bad signature`, while the same request signed over the query-aware base passes the signature and replay layers and fails only on payload validation (`400 agent_id and job_id required`); `deploy-state/current.sha` reads the new SHA; the application-log sweep found zero `Bad signature` entries from live traffic, zero tenancy refusals, zero fatals; `/login.php` HTTP 200 in 0.047s; the every-minute alert cron ticked normally on the deployed tree at 01:11Z.) Superseded: `9ad2561844d2f346a11e42b0b8decee78f106c46` (PR #294 — the Phase 7 T-5 tail release, 2026-08-09: audit `31340512195` `AUDIT OK`; protected deploy `31340553098` `DEPLOY OK`; receiver backup `milepost-backup-20260809T225436Z-9ad2561844d2f346a11e42b0b8decee78f106c46.iOimj9` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. Ships (1) the query-signing tail — `rt_call()` signs the query-aware base (`path?query`) so `/internal/presence`'s `agent_ids` and `tenant_id` ride inside the HMAC, and `serviceSign.js` verifies ONLY that base (transitional path-only fallback removed) — and (2) the founder-decided retirement of the two caller-less svc endpoints `job_create.php` and `agent_policy.php` (T-5 doc §8 Q1; `tenancy_svc_claims.test.js` pins their absence; the four live endpoints kept their gates byte-identical). Verified by EXECUTION on the deployed code: `deploy-state/current.sha` reads the new SHA; the retired endpoints answer 404 while `job_result.php` stays 405-alive; `/healthz` through `rt_call()` returns `ok` with 4 connections. **Execution testing also FALSIFIED a premise of this slice:** the production RT container does NOT verify query-aware signatures — a signed probe showed it 401s the query-aware base and accepts path-only, because the 2026-08-09 §0.6 five-file scp omitted `serviceSign.js`/`portalClient.js` (changed by the never-shipped-to-box `4bb1579`). Until the founder's full-`src/` scp + compose rebuild lands, query-carrying presence GETs fail signature and the portal degrades exactly as designed — live tiles fall back to the MySQL snapshot, `rt_agent_online()` reads conservative-offline (fail-closed for destructive-action gating), and RT job dispatch (a query-less POST) is unaffected. The rebuild block was handed to the founder the same evening. **CLOSED 2026-08-09 ~23:51Z:** the full-`src/` rebuild ran (founder-authorized, assistant-executed) and was verified by execution — correct query-aware signature 200, retired path-only signature 401, tampered query 401, right/wrong-tenant presence asymmetry intact, both Docker networks re-attached, 4 agents back in 3 s, zero errors either side; evidence in the RT deployment record M18. The presence-degradation interim is over: `agent_ids` + `tenant_id` are HMAC-protected end-to-end.) Superseded: `463aee10784bafb5a473b8c1c6425b2ecb2c02dd` (PR #291 — the Phase 7 T-5 real-time + service-channel scoping release, 2026-08-09: audit `31337747385` `AUDIT OK`; deploy `31337804458` `DEPLOY OK`; backup `20260809T214924Z`; details in the 1E.2 section note and the T-5 record doc). Superseded: `927d3296d89c2c40dd071d5795299c2773f332ff` (PR #289 — the Phase 7 T-4 enrollment + installer scoping release, 2026-08-09: audit `31333094533` `AUDIT OK`; protected deploy `31333124959` `DEPLOY OK`; receiver backup `milepost-backup-20260809T200046Z-927d3296d89c2c40dd071d5795299c2773f332ff.HlY84h` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. An enrolling device's tenant now derives key → client → tenant through the two new pinned resolvers; enrollment refuses client-less keys, unresolvable/non-active tenants, and cross-tenant re-enrolls with audited reasons behind a generic outward response; the agents INSERT is tenant-stamped and every enrollment write runs bound; key creation requires a client; both installer pages joined the closed world (seam ledger 11 files / 56 calls). Verified by EXECUTION on the deployed code: the legacy download lookup with an unknown 64-hex key ran the `enrollment_key` resolver end-to-end against the production database (generic 404), a deliberate enrollment attempt with an unknown key returned the correct JSON refusal (403, `Enrollment key not recognized`), and login stayed 200. Operator follow-up open: the ONE client-less production key (of 42) is refused at enrollment until assigned or retired — it renders "no client — enrollment refused" on the key list. `tenancy.mode` remains `single`; signed templates stay shared.) Superseded: `1ac0920e787d829997b940f6427028c7f4c85b1b` (PR #287 — the T-3 follow-up, 2026-08-09: audit `31331134779` `AUDIT OK`; protected deploy `31331178720` `DEPLOY OK`; receiver backup `milepost-backup-20260809T191617Z-1ac0920e787d829997b940f6427028c7f4c85b1b.4CETr1` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. One deployable-file change — `script_save()`'s INSERT now stamps `tenant_id` via `tenant_require()` after the founder retired the 4A.4 freeze-of-the-freeze assertion that had structurally blocked the reviewed re-pin (T-3 record doc §5); the write-guard ledger closes at its floor, 2 files / 2 INSERTs, both lineage-blocked. Also records four founder rulings of 2026-08-09: the wider-rollout gate's opening condition (CLOSED until T-SR passes, then client-by-client founder-approved expansion; D8 deferred), the reconstructed `users.suite_subject` migration record (below, at the 2026-08-02 release), the `vuln`/`compliance` kill-switches confirmed staying ON, and the already-retired `phase4_readiness_audit` guard bullet cleared. Verified: login 200 and the session gate redirecting correctly on the deployed tree; the stamped create-branch is admin-session-only and follows the identical pattern already proven live in seventeen sibling sites since the T-3 deploy.) Superseded: `a87a8384b248201c5ff36ec1b037762b9ec4193c` (PR #285 — the Phase 7 T-3 auth-and-claims release, 2026-08-09: audit `31329626163` `AUDIT OK`; protected deploy `31329849825` `DEPLOY OK`; a first deploy dispatch `31329714874` was correctly REFUSED by the confirmation-phrase gate (fail-closed, nothing touched); receiver backup `milepost-backup-20260809T184555Z-a87a8384b248201c5ff36ec1b037762b9ec4193c.FJQ0uX` with `deploy-receipt.json`; `migration=none`, `config.php` untouched, no rollback. Ships the `8west:tenant` claim resolution with its seven-reason fail-closed deny vocabulary, the pinned resolver registry (`tenant_resolve_by`), tenant-stamped SSO provisioning, the 18 blocker-1 re-throws, and the ledger pay-down (seam 13 files/60 calls; writes 3 files/3 INSERTs). Verified by EXECUTION on the deployed code: `/login.php` and `/password_reset.php` HTTP 200, and a deliberate failed login POST ran the new `login_email` resolver end-to-end against the production database — clean refusal, zero fatals, zero tenancy refusals. The live 8 West ID issuer was independently confirmed the same day (no changes made): every minted token carries `8west:tenant` = `8west` (string, signature-verified, token fingerprint prefix `211eed8b58443af5`), Milepost's registry row is `slug=8west, name=8 West IT, status=active` — an exact match — and the producer rules (lowercase, never renamed, never recycled, `8west`/`internal` never customer-assigned) hold on the live producer. `tenancy.mode` remains `single`.) Superseded: `d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36` (PRs #282 + #283 — the Phase 7 T-2 tenancy release, 2026-08-09: audit `31322244229` `AUDIT OK`; deploy `31322321050` `DEPLOY OK` **with the pinned `phase7_t2_tenancy` migration applied by the protected mechanism** — its fifth catalog entry, the first migration since 4A.8 to ship through the pinned path rather than a founder SSH session — after a verified logical DB backup `milepost-dbbackup-20260809T155358Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.sql` (29,932,682 bytes, SHA-256 `e91766643eddae778a158c2e5b49dd96f60119e0294704c599f1c52db9271c41`); `MIGRATION APPLIED` with the applier's full sixteen-table `schema_ok` acceptance; migration receipt `milepost-migration-receipt-20260809T155358Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.json` `verification: ok`; receiver backup `milepost-backup-20260809T155406Z-d902a4b1842cb2d54ffb9f25f8ed9641c71f7d36.b9DGQM`; server-side tooling founder-installed to `/srv/8west/apps/milepost/deploy/` immediately beforehand with replaced files in `.bak-20260809` and every install SHA-256-verified byte-identical to the repository; `config.php` unchanged; no rollback; verified by execution — `/login.php` HTTP 200 in 0.16s ON the new schema, the request path that reads the brand-new `users.tenant_id` through `tenant_resolve()`, with zero fatals and zero tenancy refusals in the application log). Superseded: `85f9b274c612b55411147372a730d0988c77a556` (PR #280 — strict shared installer-evidence validation and confirmed-success-only Wake-on-LAN verdicts; audit `31291016741` `AUDIT OK`, deploy `31291052428` `DEPLOY OK`, post-deploy audit `31291093047` `AUDIT OK`; exactly three deployable files changed; backup `milepost-backup-20260809T024728Z-85f9b274c612b55411147372a730d0988c77a556.sWD3Rm`; `migration=none`, `config.php` unchanged, no rollback; public login HTTP 200 and logout finished HTTP 200 at the central 8 West ID login). Superseded: `f9ce4cfa1505db9f10e91736cdfcb467f54d35b7` (email-login and corrected migration ordering), `e6b4a842ba9532982fe8e7daa4ee8b9137b089ca` (PR #278 first installer/WoL audit slice), and `c555093cdd36137f8ef9d17b262b0d83553422e8` (PR #277 tenancy binding). **Six 2026-08-08 deploys — PRs #268/#270/#271/#272/#274/#276 — went unrecorded while they happened, leaving this constant five releases behind the running server for the second time in one day.** **THE FIVE UNRECORDED 2026-08-08 DEPLOYS, entered retroactively 2026-08-09** — each ran the full audit-then-deploy gate and each was verified by execution at the time; only the written record was skipped. `99f317f3096e2fff061b897c5a403f09d564ffae` (PR #270 — the tenancy scoping seam, T-1 stage 1: one gate, a closed-world guard, fail-closed on absence). `d7d564c4e33e931adaffac8e55ee2d3b9e1ec0f2` (PR #271 — the guard's two blind spots repaired, plus tenancy batch 1: ten session-authed pages). `66d42c6bf6c4a5d88cab4196d8fbcc54109c4aca` (PR #272 — `tenant_prepare()` and batch 2: six more pages). `ae9a5c78c7d6b4b5b21fd7b5aff712130e1953f0` (PR #274 — three stale slice guards retired by founder decision, plus batch 3: nine pages including `agent_timeline.php`, which the retired freeze had made unmigrable). `43f20abb89f82dad0aca3d75d6262669419df8f3` (PR #276 — the two LAN fixes, the pre-flight installer drift check, and the automation findings). Superseded detail: `4d56a5944b0ea78e71914ce6e80aff0c425b907b` (PR #268 — central 8 West ID logout; read-only audit `31276310455` `AUDIT OK`, protected deploy `31276354147` `DEPLOY OK`, backup `milepost-backup-20260808T201316Z-4d56a5944b0ea78e71914ce6e80aff0c425b907b.SSHssB`, receipt `deploy-receipt.json`, `migration=none`, `config.php` unchanged, no rollback; public `/logout.php` ended at `https://id.8westit.com/login.php` with HTTP 200). **Those tenancy and Westy changes are now DEPLOYED — PRs #270, #271, #272, #274, #276 and #277 all reached production between 2026-08-08 and 2026-08-09; this row no longer describes them as merged-but-not-live.** Superseded detail: `1cc9ced618aaf5db1f867c3173250ffdbed1a4d3` (PR #264 — Wake-on-LAN targets and senders resolve from LAN discovery when `agents.local_ip` is blank; both LAN suites repaired and wired into CI after being found orphaned, one of them fatal partway through. Audit `31263172477` `AUDIT OK` then `DEPLOY OK` 2026-08-08T14:57Z, run `31263231821`, receiver backup `20260808T145742Z`; `migration=none`, `config.php` untouched, no rollback; verified by EXECUTING the deployed resolver against production data). Superseded detail: `41fef3aee45d3ef5943f327757f8f2d5ab2281f0` (PR #263 — suite-wide MFA authentication evidence; runs `31253849934` / `31253876204`, 2026-08-08T10:56Z; **live but unrecorded until 2026-08-08**). Superseded detail: `587e14e97d33eae4796d51c4df54917a9e3a9c43` (PR #258 — the device page no longer scrolls itself down while a job runs (`showOutput()` scrolled on every poll tick and on the page-load auto-resume; scrolling is now opt-in per call site and pinned by a guard), and the Westy chat survives navigation via bounded per-tab `sessionStorage` keyed by user id, with approvable draft cards deliberately NOT restored. Audit `31248563927` `AUDIT OK` then `DEPLOY OK` 2026-08-08T08:32Z, protected deployment run `31248590067`, receiver backup `20260808T083202Z`; `migration=none`, `config.php` untouched, no rollback). Superseded detail: `fa2b6db55db9ec4dbaf53e0a6a7ab515829766c8` (PRs #259 + #260 — the Westy restoration: the chat reply schema shrunk back under the provider's compiled-grammar limit, which had been refusing EVERY chat outright with "The compiled grammar is too large" long enough that the drafting path may never have worked in production; plus real failure-reason logging on `assistant_chat.php` and `installer_manifest.php`, since the discarded provider sentence was what made the outage expensive to diagnose. Audit `31245259593` `AUDIT OK` — live tree matched the expected baseline, no drift — then `DEPLOY OK` 2026-08-08T07:03Z, protected deployment run `31245305521`, receiver backup `20260808T070342Z`; `migration=none`, `config.php` untouched, no rollback). Superseded detail: `29d5f5eab28c0985318a2c033fd40ad058e09a7e` (PR #257 — the avatar the CSP blocked, which rendered as a broken image; `DEPLOY OK` 2026-08-07T20:15Z, protected deployment run `31214975970`, receiver backup `20260807T201459Z`; `migration=none`, `config.php` untouched, no rollback). Superseded the same day, both now **historical**: `8ef68744cc3091fa7a43b9a37e1afac249e65091` (PR #255 — the avatar matched on the immutable suite subject; deploy `31154615603` `DEPLOY OK`, backup `20260807T063816Z`) and `a9020ac7c93bb78ecc7e4c6316b5b103f484dd9a` (PR #254 — app-drawer sidebar and icons; deploy `31147442688` `DEPLOY OK`, backup `20260807T042719Z`). Superseded detail: `5fbd91c39c20895e454ced6c83a24d8a934861f0` (the 8 West IT 365 app drawer + the Phase 6 completion boundary + backlog entries; `AUDIT OK` then `DEPLOY OK` 2026-08-07, receiver backup `20260807T033342Z`; `migration=none`, `config.php` untouched, no rollback; **verified by EXECUTING the deployed drawer on the production PHP** — it renders 1,385 bytes with the nine-square waffle, shows the honest sign-in prompt without a suite token, and leaks no app list; zero PHP fatals and zero HTTP 500s after the deploy). Superseded detail: (PRs #243/#246/#247 — the 6.3b compliance evidence packs, the CI orphan fix and the client-report range-link fix; `DEPLOY OK` 2026-08-06, receiver backup `20260806T092927Z`; `migration=none`, `config.php` untouched, no rollback; verified by EXECUTING the shared signal gatherer against real production data after the deploy). Superseded detail: (PR #241 — the `cfg()`-arity hotfix; `DEPLOY OK` 2026-08-06, receiver backup `20260806T072422Z`; `migration=none`, `config.php` untouched by the workflow, no rollback; the fix was verified by EXECUTING the deployed render path on the production PHP CLI in both switch states, not merely by the workflow's `DEPLOY OK`). **Historical next-baseline record at that time: `90af18f0083855728099b482da1bf34a4d679f93`.** The deploy target is now EC2 — see 1E.2. |
| **1E.2** | **EC2 production re-baseline & protected-deployment retargeting** | **COMPLETE (2026-07-18).** Receiver retargeted to EC2; audit reconciled to `AUDIT OK`; controlled adoption recorded `28b8d537…`; protected deployments are operational. This is infrastructure/deployment completion, not product-v1.0 completion. |
| 2 (delivered slices) | Proactive monitoring & smart alerting | **PARTIAL against the original Phase 2 scope.** Core telemetry, service monitoring (2.1), the escalation-chain reminder core + Teams channel (2.2), dynamic baselines + anomaly review (2.3 slice 1), and the NOC dashboard + per-site drill-down (2.4) are delivered as bounded slices. **2026-07-19: baseline-anomaly alerting (2.3 slice 2) and dependency-aware notification suppression (2.3 slice 3) are implemented in code, both DEFAULT-OFF** — `alerts.baseline` absent = byte-identical, and no `alert_dependency` policy key exists until an admin authors one; **turning either on in production is its own approval-gated release, not done** (see `docs/PHASE_2_3_2_BASELINE_ALERTING.md`, `docs/PHASE_2_3_3_DEPENDENCY_SUPPRESSION.md`). **NOC acknowledge-from-the-board (2.4 slice 3) shipped 2026-07-19** — the ack delegates to the existing reviewed `alerts_action.php`; no NOC file gained a write path. Smarter Alerts v1's portal and workflow schema are live; Windows sensor acceptance remains open. The custom-metrics follow-up is source-ready and awaits its own release. Still incomplete: SMS/push channels, richer dependency modelling, later sensor breadth, and founder-configured production use of the remaining gates. |
| **3** | **Patch & Software Management** | **PARTIAL against the original roadmap.** Windows Update scan/report and winget actions exist; ring rollout, health-gated promotion, automatic rollback, full compliance, and license-management scope remain incomplete. |
| **4** | **Automation & Self-Healing** | **PARTIAL.** Substantial code and read-only review surfaces exist, but controlled activation, complete capability coverage, and production evidence remain unfinished. |
| **4A** | **Automation production audit & controlled activation** | **next priority after Phase 1E.2 — in progress; NOT complete** (Phase 1E.2 is the single immediate priority; see the priority order below) |
| **4A.1** | **Automation production-readiness audit surface** | **released and visually accepted — read-only visibility slice (no activation)** |
| **4A.2** | **Automation execution containment & safe defaults** | **released and visually accepted — DEFAULT-OFF scheduled-script gate, saves never activate, toggles gated server-side (no activation)** |
| **4A.3** | **Automation safety inventory & review packet** | **released and visually accepted — read-only review surface deployed to production at `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3`; `production_ready`=false; activated nothing** |
| **4A.4** | **Version-bound automation approval gate** | **RELEASED and browser-accepted; activates nothing; `production_ready`=false.** Approval bound to the exact current revision; ON toggle + both autonomous dispatchers require version-bound approval; append-only decisions. **The migration WAS applied** (adopted via the incident-bound recovery after deploy `29515119556` failed its verifier; an incident-bound recovery receipt exists under the deploy-state backups). `automation_approval_decisions` existed with **zero rows** when this row was written — **no longer true**: as of 2026-08-08 it holds **19 decisions** (all user 1, 2026-07-29/30, including one rejection), and 6 schedules plus 1 automation are enabled with both masters armed. See the automation record-correction section near the top. The gate itself behaved correctly — every activation is traceable to an approval of that exact revision. Deployed to production at `8888f50278d4a34349461f98b6064630d430965f`; accepted production has since advanced to `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`. |
| **4A.5** | **Script Library Safety Audit** | **implemented in code; read-only; activates nothing; `production_ready`=false.** Classifies every saved script by content-risk signals (destructive / elevation / remote-exec, etc.), AI-review status, declared risk, and reachability by an enabled schedule/automation — the script body is read only to derive signals and is never shown. No engine/migration/config change; Phase 4A remains NOT complete. |
| **4A.6** | **Automation Review Closeout** | **implemented in code; read-only; activates nothing; `production_ready`=false.** Closes the last two `audit_pending` surfaces: a self-healing-playbook review (actions classified via the 4A.5 catalogue, operational impact, library presence, enabled references) and an activity-history verification that classifies each run strictly from real job evidence (`done`=success only; a missing/absent job is never success; counts are the recent window not all-time; an empty result is ambiguous — no activity OR unavailable — never "nothing dispatched"). Readiness reports all three non-gated audit surfaces (`script_library`, `self_healing_playbooks`, `activity_history`) as `review_available`; no engine/migration/schema change; Phase 4A remains NOT complete. |
| **4A.7** | **Approval coverage roll-up** | **released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27); read-only; activates nothing.** The readiness panel now shows real version-bound approval coverage — scripts, scheduled scripts, and event automations, each with effective-state counts in the fixed 4A.4 state order — instead of only "gate on unverified." Unavailable approval storage is reported as unverified, never as coverage; an approved count remains one prerequisite among several (master switch, individual enablement, AI review) and never implies readiness. Phase 4A remains NOT complete. |
| **4A.8** | **Assistant activation bound to the version-bound approval gate** | **released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27); the migration WAS applied via the protected migration mechanism (receipt `20260728T015047Z`, verification `ok`, full DB backup first, applied artifact byte-identical to the repository-pinned checksum); approved nothing AT THE TIME — `automation_approval_decisions` had 0 rows when this shipped; it holds **19** as of 2026-08-08, one of them the assistant's own fingerprint (decision id 1, 2026-07-29).** The assistant is usable iff `ai.enabled` AND approval of its exact current fingerprint (provider/model/prompt-hash/type-catalog — never a secret, so key rotation never invalidates an approval); generate/analyze refuse (403) before any provider call, budget use, or audit row; the Approvals page gains the assistant as a fourth subject (same typed-phrase, append-only flow). Phase 4A remains NOT complete. |
| **4A.9** | **Computed production readiness** | **released; deployed to production at `8a5a4fab73d7404dd9feb50167b376aaf38877e6` (2026-07-27); read-only; activates nothing.** The readiness panel's `production_ready` is computed from injected 4A.7/4A.8 evidence — true only when every script, schedule, automation and the assistant are approved at their exact current revisions (anything missing, unavailable or ambiguous fails closed); even a true verdict is a coverage snapshot, not a release sign-off. **Historical release-time state:** false with 0 approvals. That count is superseded by the measured 2026-08-08 posture (19 decisions, 6 enabled schedules, 1 enabled automation) in the automation correction above. Phase 4A remains NOT complete. |
| **4B** | **Self-Healing v2 and tenant script sharing** | **LIVE FOR BOTH ACTIVE TENANTS (2026-08-22; SIGNAL SCOPE NARROWED 2026-08-24).** The four ordered migrations, application, one-minute runner, and passive verifier are live. The named `8WV-FRANKIE` canary first proved one real `healed / alert_resolved` outcome with zero foreign-device or foreign-tenant runs. Frankie then authorized direct pre-launch activation: both tenants own all 47 Built-in scripts and each has an enabled global signal policy. Production feedback exposed BITS and Windows Update as invalid continuously-running service signals: both are normally idle Manual/Trigger Start services, so those monitors and automations are Off and their scripts remain manual. Each tenant now has four exact approved/enabled v2 rules covering three guarded repairs. Community publish/import/upgrade gates are literal true and withdrawal remains available. The Community shelf honestly starts with zero publications/imports; no fake share was manufactured. Future real alerts and tenant publications provide the product feedback loop. |
| **Runtime consolidation** | **Cron split-brain elimination + PHP diagnostics relocation** | **released to production at `28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`; activated nothing. Detail below.** |
| **LAN** | **Network discovery, Wake-on-LAN & push deployment** | **Shipped to production 2026-07-22 (PRs #138–#141, deploys `29925366553`/`29936650352`/`29942402897`/`29944156779`) behind the independent DEFAULT-OFF gates `lan_discovery.enabled` and `lan_deploy.enabled`; both additive migrations applied founder-executed after mysqldump backups.** Agents 1.7.0+ scan their own /24s and report to the new Network page (nodes grouped by client → network, `matched_agent_id` badges); Wake-on-LAN works via an online agent on the segment (device-page + Network-page Wake buttons); push-deploy queues `lan_deploy` jobs (ticket-authed patched MSI, release-pinned hash, identity → stored-credential → console-prompt auth ladder, AES-256-GCM credential store decrypted only into the claiming agent's job). **Production state: `lan_discovery` ENABLED (first live scans recorded same day); `lan_deploy` remains OFF pending the 1.8.0 rollout (canary posture, `fleet_wide=false`) and a founder flip.** The rollout surfaced and fixed the sticky canary-opt-in incident (PR #141 — per-device update opt-ins are now consumed on first reach; stale flags cleared). The PR #137 security-hardening batch (self-update trust anchor, RBAC, headers, svc query-signing) shipped in the same round (deploy `29915320558`). **Follow-up (2026-09-01, Windows-only scope):** the Network page now verifies push-deploy outcomes — each node touched by a `lan_deploy` job carries a verdict tag (`queued`/`deploying`/`installed…`/`enrolled`/`deploy failed`/`never enrolled`) computed from the job's per-target output and the matched agent's `enrolled_at` (a match predating the install does not count; a 1-hour grace separates "installed…" from "never enrolled", whose tooltip names the real suspects). Portal-only change: no agent, schema, or contract change. **Automatic agent installs (2026-11-14):** Frankie lifted the ban for the Milepost agent only, in his words "Lift the auto-install ban." Bitdefender fleet installs stay prohibited (the Bitdefender section and CLAUDE.md rule 8 are unchanged). The push now installs only the signed, unmodified MSI: the sending agent reads the ticket-authenticated install manifest, checks the installer's size, SHA-256 and signer (pinned in the agent build to the certificate that signed the agent itself), and passes the enrollment key to Windows Installer in memory as `ENROLLKEY`; `installer_patched.php` and byte-patching are gone. Jobs go only to agents advertising `lan_agent_install`, and a refused password is never retried on another computer in the same job. Admin approval per device, a canary followed by capped batches, and per-install audit rows follow in later slices; `lan_deploy.enabled` stays off until its own release. |
| 5.1 | Technician Workspace slice | **COMPLETE as a bounded slice; founder-accepted 2026-07-18.** This does not complete original Phase 5. |
| 5.2 | Live background terminal slice | **COMPLETE as a bounded slice; founder-accepted and activated 2026-07-18.** This does not complete original Phase 5. |
| 5 (original phase) | Modern Remote Tools & Technician UX | **PARTIAL.** Workspace and terminal slices exist; the remaining background tools, remote-session hardening/recording/audit, mobile app, and command palette remain. |
| 6 | Security and broader endpoint coverage | **COMPLETE against the founder-ratified Phase 6 boundary (2026-08-06), with the accepted gaps recorded above.** Completion does not erase those gaps or complete every original-roadmap security capability. |
| 7 | Multi-tenancy | **COMPLETE AND LIVE FOR POOL ISOLATION, LIFECYCLE, SIGNED TENANT PROVISIONING, AND FIRST-ENDPOINT ONBOARDING.** T-0 through T-5, T-7, endgame Slices A-C and both remediation rounds are deployed; T-SR is GO. The lifecycle/reclaim behavior first shipped at `55d6575987c6e36871aa7e82bc0709cee709331f` via protected deploy `31460685148`, with post-deploy audit `31460737023`, and remains in current production. It fulfils T-0's reclaim ruling: suspend/close atomically move non-archived endpoints to the exact reserved house client `8 West Reclaimed Devices`, preserve first origin, disable keys, stop pending jobs/tool/patch work, skip pending alert deliveries, dead-letter undelivered service-outbox rows, update status, and audit. Reactivation is status-only: device/key restoration is deliberate/manual and stale queued messages remain retired. Customer tenants are created only through the HMAC-authenticated 8 West ID receiver with an atomic durable receipt; the former browser/config one-slug doorway is retired. Rollback to `single` is forbidden. See [`PHASE_7_POOL_ACTIVATION_READINESS.md`](PHASE_7_POOL_ACTIVATION_READINESS.md). |
| **7.3** | **SNMP network discovery and monitoring** | **PARTIAL.** Per-client SNMPv3 secrets/tests, bounded discovery, exact-device health/history, tenant-owned availability incidents and traced email delivery, latest interface state/current traffic plus error/discard history/charts, LLDP latest-neighbor/topology, and exact-interface link-down/utilization/error/discard rules are deployed. Owner-approved ongoing health monitoring is active for the two existing RPM devices through RPM-DC1 on Agent 1.26.24; both passed two consecutive natural five-minute cycles. Port listing and link mapping are on for RPM's two devices; the server-wide scan switch is on, and no client has turned on a Device scan yet. Alerts, rule policies and the router target remain off. Network scanning for every client is live (Frank, 2026-11-14: "yes you can turn on network scanning for all clients. No sense in turning it on for only one client"): each client's admin turns on a Device scan on the client's Network tab with typed consent for an exact range, and the server-wide `discovery_enabled` switch no longer pauses health ([controller](SNMP_HEALTH_PILOT_CONTROLLER.md#network-scanning-for-every-client)). Device scan for more networks per client is built and awaiting release (Frank, 2026-11-15: "We need to be able to scan more vlans like the 192.168.3.0/24 or the wifi i think is 192.168.4.0/24 vlans"): an admin picks a client's networks from its UniFi or types them, each network is its own scan with one typed permission, and the server checks at every claim and renewal that each network is the client's own ([controller](SNMP_HEALTH_PILOT_CONTROLLER.md#network-scanning-for-every-client), [UniFi networks](UNIFI_NETWORK_INTEGRATION.md#api-and-credential-boundaries)). One device list per client is built and awaiting release: the first tab of a client's Network row, **All devices**, shows administrators one row per real device from the client's computers, LAN scan, SNMP devices and saved UniFi inventory, read-only, with a Milepost computer always naming its row ([All devices](NETWORK_ALL_DEVICES.md)). See the [activation record](deployment/MILEPOST_FEATURE_ACTIVATION_20261105.md). Richer inventory, traps, broader-vendor acceptance, and the non-SNMP 7.3 siblings remain open. |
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
completes neither Phase 4 nor Phase 4A. See `docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md`.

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
separate future release authorization.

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
`28b8d537fa7ef8e2f2a813b980ce34b7cb27bf15`; `28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3` is historical.

**Phase 4A.5 — implemented in code; read-only; activates nothing (Script Library Safety Audit).** A read-only
GET-only surface (`portal/public/script_audit.php`, driven by the pure `script_safety_snapshot()` in
`portal/lib/script_audit.php`) that classifies every saved library script by content-risk signals (destructive
file operations, service disruption, shutdown/reboot, registry writes, security-tooling changes, remote
download / dynamic execution, elevation, account management, encoded commands), AI-generated-and-not-approved
status, declared risk level, and reachability by an ENABLED schedule or automatic fix. It fills the
`script_library` `audit_pending` gap the readiness snapshot flags, which Phase 4A.3 did not cover. **The
script body is read only to derive fixed risk signals and is never shown, logged, or emitted** (proven by the
hermetic PHP test's no-leak assertion). It changes no execution engine, applies no migration, flips no switch,
approves nothing, and keeps `production_ready` false.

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
   portal releases are deployed. Ongoing health monitoring is now active only for the two approved RPM
   devices; discovery, interfaces, LLDP, alerts and rule policies remain off. Remaining engineering is
   separately gated: richer inventory, authenticated traps, and broader-vendor acceptance. Preserve
   the current approved monitoring scope while planning those separate increments.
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
     `docs/PHASE_1F1_POLICY_INHERITANCE_CORE.md` and
     `docs/PHASE_1F2_POLICY_AUTHORING.md`.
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
